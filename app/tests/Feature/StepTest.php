<?php

use App\Application\Operations\Operations;
use App\Application\Operations\Runner;
use App\Application\Operations\RunOperation;
use App\Application\Planning\Plan;
use App\Infrastructure\Demo\Simulator;
use App\Models\Domain;
use App\Models\MailDomain;
use App\Models\OperationStep;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// Chaque étape prise seule : refus, pannes et attentes. Le chemin nominal est couvert par les parcours complets.

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
});

/** Exécute une seule étape. @param array<string, mixed> $input @param array<string, mixed> $state état de départ de l'étape */
function run_step(Domain $d, string $handler, array $input = [], array $state = []): OperationStep
{
    Queue::fake();
    $op = app(Operations::class)->start($d, 'test', 'Essai', (new Plan)->step($handler, $handler, 'Étape', '', $input), test()->user->id);
    $op->steps->first()->update($state);
    app(Runner::class)->run($op);

    return $op->steps()->sole();
}

function local_domain(string $fqdn = 'local.test'): Domain
{
    return test()->ws->domains()->create(['fqdn' => $fqdn, 'unicode' => $fqdn]);
}

/** Domaine vérifié chez Resend, sans passer par l'assistant. @param array<string, mixed> $o */
function sender(Domain $d, array $o = []): MailDomain
{
    Simulator::set(['resend/domains/d1' => ['id' => 'd1', 'name' => $d->fqdn, 'status' => 'pending', 'records' => []]]);

    return $d->mailDomains()->create($o + ['fqdn' => $d->fqdn, 'status' => 'verified', 'remote_id' => 'd1']);
}

it('refuse une étape Cloudflare sur une zone tenue ailleurs', function (string $handler) {
    $step = run_step(local_domain(), $handler, ['names' => ['@']]);
    expect($step)->status->toBe('failed')->message->toContain('Cloudflare')->and(Simulator::log())->toBe([]);
})->with(['dnssec', 'waf', 'https', 'proxy', 'ns_wait', 'nameservers']);

// --- DNSSEC ------------------------------------------------------------------------------------

it('guide la publication du DS quand le registrar ne l’accepte pas', function (bool $claims) {
    $c = connect($this->ws, 'infomaniak');
    if ($claims) { // annoncé possible, refusé au moment d'écrire
        $c->update(['capabilities' => ['dnssec' => ['available' => true]] + $c->capabilities]);
    }
    Simulator::set(['registrar/signe.test' => ['expires' => now()->addYear()->toIso8601String(), 'autorenew' => true, 'ns' => [], 'ds' => [], 'at' => 'infomaniak']]);
    $d = managed($this->ws, 'signe.test');
    $d->update(['registrar_id' => $c->id]);
    $step = run_step($d, 'dnssec');
    expect($step)->status->toBe('action_required')->submitted_at->toBeNull()->and($step->output['confirmable'])->toBeTrue()->and($step->output['ds'])->toContain('IN DS');
    if (! $claims) {
        expect(run_step($d, 'dnssec', ['confirmed' => true]))->status->toBe('waiting')->submitted_at->not->toBeNull();
    }
})->with(['connu d’avance' => false, 'découvert à l’envoi' => true]);

it('attend la clé de signature puis s’arrête si le registrar refuse le DS', function () {
    $d = managed($this->ws, 'cle.test');
    Simulator::set(['zones/zone-cle.test/dnssec' => ['status' => 'pending'], 'registrar/cle.test' => ['expires' => now()->addYear()->toIso8601String(), 'autorenew' => true, 'ns' => [], 'ds' => [], 'at' => 'gandi']]);
    $d->update(['registrar_id' => connect($this->ws, 'gandi')->id]);
    expect(run_step($d, 'dnssec'))->status->toBe('waiting')->message->toContain('prépare la clé');
    Simulator::set(['zones/zone-cle.test/dnssec' => null]);
    Simulator::fail('#^POST gandi.sim.test.*dnskeys#', 400);
    expect(run_step($d, 'dnssec'))->status->toBe('failed')->submitted_at->toBeNull();
});

// --- WAF, proxy, HTTPS ---------------------------------------------------------------------------

it('n’ajoute aucune règle quand l’offre est pleine ou le droit absent, et réessaie après une panne', function () {
    $d = managed($this->ws, 'regles.test');
    $rules = array_fill(0, 5, ['description' => 'À moi', 'action' => 'block']);
    Simulator::set(['zones/zone-regles.test/rules' => $rules]);
    expect(run_step($d, 'waf'))->status->toBe('action_required')->message->toContain('Rien n’a été modifié');
    Simulator::fail('#rulesets#', 503);
    expect(run_step($d, 'waf')->status)->toBe('waiting');
    Simulator::fail('#rulesets#', 403);
    expect(run_step($d, 'waf')->status)->toBe('failed')->and($d->fresh()->service('waf')->state)->toBe('error')
        ->and(Simulator::state()['zones']['zone-regles.test']['rules'])->toBe($rules);
});

it('garde les sites joignables tant que le serveur ne présente pas de certificat', function (string $handler) {
    $d = managed($this->ws, 'origine.test', [['type' => 'A', 'name' => '@', 'content' => '1.1.1.1']]);
    $d->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1']);
    Simulator::fail('#^HEAD origine.test/#', 'timeout', 2);
    expect(run_step($d, $handler, ['names' => ['@']])->status)->toBe('waiting');
    $step = run_step($d, $handler, ['names' => ['@']], ['attempts' => 9]);
    expect($step)->status->toBe('action_required')->message->toContain('origine.test')->toContain('connexion HTTPS impossible')
        ->and(Simulator::state()['zones']['zone-origine.test'])->settings->toMatchArray(['ssl' => 'full', 'always_use_https' => 'off'])->records->r0->proxied->toBeFalse();
})->with(['proxy', 'https']);

it('refuse une adresse d’origine privée mais laisse un fournisseur externe gérer son certificat', function () {
    $d = managed($this->ws, 'prive.test');
    $d->hosts()->create(['name' => 'app', 'target' => 'external', 'address' => 'cible.test']);
    $private = $d->hosts()->create(['name' => 'nas', 'target' => 'external', 'address' => '10.0.0.4']);
    expect(run_step($d, 'https')->status)->toBe('waiting')->and($d->fresh()->service('https_strict'))->state->toBe('pending')->message->toContain('nas.prive.test');
    $private->delete();
    expect(run_step($d, 'https')->status)->toBe('succeeded')->and(Simulator::log('#^HEAD#'))->toBe([]);
});

it('ne modifie pas la zone si l’entrée à protéger manque ou passe déjà par Cloudflare', function () {
    $d = managed($this->ws, 'relais.test', [['type' => 'A', 'name' => '@', 'content' => '1.1.1.1', 'proxied' => true]]);
    expect(run_step($d, 'proxy', ['names' => ['@', 'www']]))->status->toBe('action_required')->message->toContain('www')
        ->and(run_step($d, 'proxy', ['names' => ['@']]))->status->toBe('succeeded')->message->toContain('Déjà')
        ->and(Simulator::log('#^(PUT|PATCH|POST) cloudflare.*dns_records#'))->toBe([]);
});

// --- Délégation et copie ---------------------------------------------------------------------------

it('ne change les serveurs de noms que lorsque c’est utile et sans risque', function () {
    $d = managed($this->ws, 'delegue.test');
    $d->setService('cloudflare', 'pending', null, ['nameservers' => ['Ben.ns.cloudflare.com.', 'ada.ns.cloudflare.com']]);
    expect(run_step($d, 'nameservers'))->status->toBe('succeeded')->message->toContain('déjà active');
    $d->zone->update(['status' => 'pending', 'complete' => false]);
    $step = run_step($d, 'nameservers');
    expect($step)->status->toBe('action_required')->and($step->output['needs_import'])->toBeTrue();
    $d->zone->update(['complete' => true]);
    Simulator::set(['registrar/delegue.test' => ['expires' => now()->addYear()->toIso8601String(), 'autorenew' => true, 'ns' => ['ada.ns.cloudflare.com', 'ben.ns.cloudflare.com'], 'ds' => [], 'at' => 'gandi']]);
    expect(run_step($d, 'nameservers', ['connection_id' => connect($this->ws, 'gandi')->id]))->status->toBe('succeeded')->message->toContain('déjà à jour')
        ->and(Simulator::log('#^PUT gandi#'))->toBe([]);
});

it('suit la propagation puis demande de vérifier après 72 heures', function () {
    $d = managed($this->ws, 'attente.test');
    Simulator::set(['zones/zone-attente.test/status' => 'pending']);
    expect(run_step($d, 'ns_wait')->status)->toBe('waiting')->and(run_step($d, 'ns_wait', [], ['started_at' => now()->subDays(4)]))->status->toBe('action_required')->message->toContain('72 heures');
});

it('ne recopie rien vers une zone qui fait déjà autorité', function () {
    expect(run_step(managed($this->ws, 'autorite.test'), 'zone_copy'))->status->toBe('succeeded')->message->toContain('déjà autorité');
});

it('remplace A et AAAA par un CNAME en une seule proposition', function () {
    $d = managed($this->ws, 'alias.test', [['type' => 'A', 'name' => 'www', 'content' => '1.1.1.1'], ['type' => 'AAAA', 'name' => 'www', 'content' => '2606:4700::1111']]);
    $step = run_step($d, 'dns_ensure', ['records' => [['type' => 'CNAME', 'name' => 'www', 'content' => 'cible.test', 'origin' => 'manual']]]);
    expect($step->status)->toBe('action_required')->and(collect($step->output['diff'])->countBy('op')->all())->toBe(['delete' => 2, 'create' => 1])
        ->and(Simulator::state()['zones']['zone-alias.test']['records'])->toHaveCount(2);
});

it('refuse une modification qui rendrait la zone invalide, sans rien écrire', function () {
    $d = managed($this->ws, 'conflit.test', [['type' => 'TXT', 'name' => 'www', 'content' => 'preuve']]);
    $step = run_step($d, 'dns_ensure', ['records' => [['type' => 'TXT', 'name' => 'www', 'content' => "deux\nlignes", 'origin' => 'manual']]]);
    expect($step)->status->toBe('failed')->message->toContain('sauts de ligne')->and(Simulator::state()['zones']['zone-conflit.test']['records'])->toHaveCount(1);
});

// --- Resend et Google --------------------------------------------------------------------------------

it('nomme les entrées refusées par Resend puis demande une action après 72 heures', function () {
    $resend = connect($this->ws, 'resend');
    $d = managed($this->ws, 'spf.test');
    sender($d, ['status' => 'pending']);
    $row = fn (string $record, string $status) => ['record' => $record, 'type' => 'TXT', 'name' => 'send.spf.test', 'value' => 'v', 'status' => $status];
    Simulator::set(['resend/domains/d1/records' => [$row('DKIM', 'pending'), $row('Receiving', 'failed')]]);
    $input = ['connection_id' => $resend->id, 'fqdn' => 'spf.test'];
    expect(run_step($d, 'resend_verify', $input))->status->toBe('waiting')->message->toContain('send.spf.test')
        ->and(run_step($d, 'resend_verify', $input, ['started_at' => now()->subDays(4)]))->status->toBe('action_required')->message->toContain('72 heures')->toContain('send.spf.test');
});

it('ne crée jamais deux clés d’envoi pour une réponse perdue', function () {
    $resend = connect($this->ws, 'resend');
    $d = managed($this->ws, 'clef.test');
    $mail = sender($d);
    $input = ['connection_id' => $resend->id, 'fqdn' => 'clef.test'];
    Simulator::fail('#^POST resend.sim.test/api-keys#', 403);
    expect(run_step($d, 'resend_key', $input))->status->toBe('failed')->submitted_at->toBeNull();
    expect(run_step($d, 'resend_key', $input, ['submitted_at' => now()])->status)->toBe('action_required')->and(Simulator::state()['resend']['keys'])->toBe([]);
    expect(run_step($d, 'resend_key', $input)->status)->toBe('succeeded');
    expect(run_step($d, 'resend_key', $input))->status->toBe('succeeded')->message->toContain('déjà enregistrée')
        ->and(Simulator::state()['resend']['keys'])->toHaveCount(1)->and($mail->refresh()->key_secret)->toStartWith('re_sim_');
});

it('laisse la réception et le SPF de la racine intacts', function () {
    $d = managed($this->ws, 'racine.test');
    sender($d, ['records' => [['record' => 'SPF', 'type' => 'MX', 'name' => 'racine.test', 'value' => 'feedback.test', 'priority' => 10]]]);
    $step = run_step($d, 'resend_dns', ['fqdn' => 'racine.test']);
    expect($step)->status->toBe('action_required')->message->toContain('sous-domaine de retour')->and($step->output['copy'])->toHaveCount(1)
        ->and(Simulator::state()['zones']['zone-racine.test']['records'])->toBe([]);
});

it('attend la publication du TXT Google et s’arrête sur un refus', function () {
    $google = connect($this->ws, 'google');
    $step = run_step(local_domain('externe.test'), 'google', ['connection_id' => $google->id]);
    expect($step)->status->not->toBe('succeeded')->and(Simulator::log('#webResource#'))->toHaveCount(1); // seulement la lecture faite à la connexion
    Simulator::fail('#^POST google.sim.test/siteVerification/v1/webResource#', 403);
    expect(run_step(managed($this->ws, 'refus.test'), 'google', ['connection_id' => $google->id])->status)->toBe('failed')->and(Simulator::state()['google']['sites'])->toBe([]);
});

// --- Dokploy -----------------------------------------------------------------------------------------

it('n’écrit les variables que si elles n’ont pas changé depuis la prévisualisation', function () {
    dokploy_server();
    $c = connect($this->ws, 'dokploy');
    $d = managed($this->ws, 'env.test');
    $h = $d->hosts()->create(['name' => '@', 'target' => 'dokploy', 'connection_id' => $c->id, 'service_type' => 'compose', 'service_id' => 'cmp1', 'address' => '1.1.1.1']);
    $env = fn () => Simulator::state()['dokploy']['dokploy']['services']['cmp1']['env'];
    Simulator::set(['dokploy/dokploy/services/cmp1/env' => "APP_URL=http://ancien\nAUTRE=garder"]);
    expect(run_step($d, 'dokploy_env', ['host_id' => $h->id, 'keys' => ['APP_URL'], 'fingerprint' => 'perimee']))->status->toBe('failed')->message->toContain('Refais le diff')
        ->and($env())->toContain('http://ancien');
    $preview = as_user($this->user)->postJson("/domaines/{$d->id}/hotes/{$h->id}/environnement", ['keys' => ['APP_URL']])->assertOk()->json();
    $input = ['host_id' => $h->id, 'keys' => ['APP_URL'], 'fingerprint' => $preview['fingerprint']];
    expect(run_step($d, 'dokploy_env', $input)->status)->toBe('succeeded')->and($env())->toBe("APP_URL=https://env.test\nAUTRE=garder")
        ->and(run_step($d, 'dokploy_env', $input)->message)->toContain('déjà à jour');
});

it('suit un redéploiement jusqu’à son résultat réel', function () {
    dokploy_server();
    $c = connect($this->ws, 'dokploy');
    $d = managed($this->ws, 'deploie.test');
    $h = $d->hosts()->create(['name' => '@', 'target' => 'dokploy', 'connection_id' => $c->id, 'service_type' => 'compose', 'service_id' => 'cmp1', 'address' => '1.1.1.1']);
    $sent = fn (array $o = []) => run_step($d, 'dokploy_redeploy', ['host_id' => $h->id], $o + ['submitted_at' => now(), 'output' => ['previous' => 'd1']]);
    $latest = fn (string $id, string $status) => Simulator::set(['dokploy/dokploy/deployments/cmp1' => [['deploymentId' => $id, 'status' => $status, 'createdAt' => now()->toIso8601String()]]]);
    $latest('d1', 'done');
    expect($sent()->status)->toBe('waiting')->and($sent(['attempts' => 11])->status)->toBe('action_required');
    $latest('d2', 'running');
    expect($sent())->status->toBe('waiting')->message->toContain('en cours');
    $latest('d2', 'error');
    expect($sent()->status)->toBe('failed')->and(Simulator::log('#redeploy#'))->toBe([]);
    expect(run_step($d, 'dokploy_redeploy', ['host_id' => $h->id])->status)->toBe('waiting')->and(Simulator::log('#compose.redeploy#'))->toHaveCount(1);
});

// --- Achat --------------------------------------------------------------------------------------------

it('ne commande pas un domaine déjà au compte, sans prix, ou refusé par le registrar', function () {
    $gandi = connect($this->ws, 'gandi');
    $quote = ['currency' => 'EUR', 'first_year' => 12.0, 'renewal' => 18.0, 'privacy_price' => 0.0];
    $buy = function (string $fqdn) use ($gandi, $quote) {
        $d = local_domain($fqdn);
        $d->update(['registrar_id' => $gandi->id]);

        return run_step($d, 'purchase', ['connection_id' => $gandi->id, 'quote' => $quote]);
    };
    Simulator::set(['registrar/acquis.test' => ['expires' => '2030-01-01T00:00:00Z', 'autorenew' => true, 'ns' => [], 'ds' => [], 'at' => 'gandi']]);
    expect($buy('acquis.test'))->status->toBe('succeeded')->message->toContain('aucune commande envoyée');
    Simulator::fail('#^POST gandi.sim.test/v5/domain/domains$#', 400);
    expect($buy('refuse.test'))->status->toBe('failed')->submitted_at->toBeNull();
    expect(Simulator::state()['orders'])->toBe([]);
});

it('s’arrête sur un prix absent, un contrôle à blanc refusé ou une commande en échec', function () {
    $gandi = connect($this->ws, 'gandi');
    $gandi->update(['base_url' => null]); // vraie adresse, interceptée par Http::fake
    $d = local_domain('sansprix.test');
    $d->update(['registrar_id' => $gandi->id]);
    $price = ['prices' => [['price_after_taxes' => 12, 'normal_price_after_taxes' => 18]]];
    $products = [['process' => 'create', 'status' => 'available']];
    $status = ['step' => 'ERROR'];
    $orders = 0;
    Http::fake(function ($r) use (&$products, &$status, &$orders) {
        if ($r->method() === 'POST') {
            $orders += $r->hasHeader('Dry-Run') ? 0 : 1;

            return Http::response(['status' => 'error', 'errors' => [['description' => 'Titulaire incomplet']]]);
        }

        return match (true) {
            str_contains($r->url(), '/domain/check') => Http::response(['currency' => 'EUR', 'products' => $products]),
            str_contains($r->url(), 'createstatus') => Http::response($status, $status === [] ? 404 : 200),
            default => Http::response([], 404),
        };
    });
    $run = fn (array $state = []) => run_step($d, 'purchase', ['connection_id' => $gandi->id, 'quote' => ['currency' => 'EUR', 'first_year' => 12.0, 'renewal' => 18.0, 'privacy_price' => 0.0]], $state);
    expect($run(['submitted_at' => now()]))->status->toBe('failed')->message->toContain('échec de la commande');
    $status = [];
    expect($run())->status->toBe('failed')->message->toContain('Prix non communiqué');
    $products = [['process' => 'create', 'status' => 'available'] + $price, ['process' => 'renew'] + $price];
    expect($run())->status->toBe('failed')->message->toContain('Titulaire incomplet')->and($orders)->toBe(0);
});

// --- Exécution ------------------------------------------------------------------------------------------

it('garde le détail d’une erreur interne hors de l’écran', function () {
    $step = run_step(managed($this->ws, 'bogue.test'), 'resend_key', ['fqdn' => 'inconnu.test']);
    expect($step)->status->toBe('failed')->message->toContain('Erreur interne')->not->toContain('MailDomain');
});

it('relance tout de suite une attente courte et ignore une opération disparue', function () {
    config(['queue.default' => 'redis']);
    $d = managed($this->ws, 'court.test');
    Simulator::fail('#^GET cloudflare.sim.test.*rulesets#', 503);
    expect(run_step($d, 'waf')->status)->toBe('waiting');
    Queue::assertPushed(RunOperation::class, 2); // le lancement, puis la reprise
    (new RunOperation('01ARZ3NDEKTSV4RRFFQ69G5FAV'))->handle(app(Runner::class));
});

it('ne confirme pas une étape qui demande une vraie correction', function () {
    $resend = connect($this->ws, 'resend');
    $d = managed($this->ws, 'bloque.test');
    sender($d);
    $step = run_step($d, 'resend_key', ['connection_id' => $resend->id, 'fqdn' => 'bloque.test'], ['submitted_at' => now()]);
    as_user($this->user)->post("/operations/{$step->operation_id}/etapes/{$step->id}/approuver")->assertStatus(409);
    expect($step->refresh()->status)->toBe('action_required');
});
