<?php

use App\Application\Operations\RunOperation;
use App\Domain\Dns\Record;
use App\Domain\Dns\ZoneValidator;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Demo\Simulator;
use App\Jobs\CapturePreview;
use App\Jobs\CheckDomain;
use App\Jobs\FetchSearchStats;
use App\Jobs\SyncConnection;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\Probe;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

// Reprises, verrous, quotas et parcours de RECETTE.md que les autres fichiers n'éprouvent pas.

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
});

/** Devis puis plan d'achat chez le registrar demandé. @return array<string, mixed> */
function purchase_config(string $fqdn, string $provider = 'gandi'): array
{
    $offers = as_user(test()->user)->postJson('/domaines/devis', ['fqdn' => $fqdn, 'buy' => true])->assertOk()->json('offers');
    $offer = collect($offers)->firstWhere('provider', $provider);

    return config_for($fqdn, ['mode' => 'buy', 'registrar_id' => $offer['registrar_id'], 'quote_id' => $offer['quote_id'], 'profile' => 'reserved']);
}

/** @param array<string, mixed> $record */
function add_record(Domain $d, array $record): Operation
{
    $p = as_user(test()->user)->postJson("/domaines/{$d->id}/zone/previsualiser", ['upsert' => [$record]])->assertOk()->json();
    as_user(test()->user)->post("/domaines/{$d->id}/zone/appliquer", ['changes' => $p['changes'], 'target_hash' => $p['target_hash']])->assertSessionHasNoErrors();

    return Operation::latest('id')->firstOrFail();
}

const DNS_WRITE = '#^(POST|PUT|DELETE) cloudflare.sim.test/client/v4/zones/.+/dns_records#';

// --- Verrou, interruption et quotas ---------------------------------------------

it('n’écrit rien tant qu’une autre opération tient le domaine, puis reprend seule', function () {
    Sleep::fake(syncWithCarbon: true);
    $d = managed($this->ws, 'verrou.test');
    $lock = Cache::lock("operation:domain:{$d->id}", 900);
    expect($lock->get())->toBeTrue();
    $op = add_record($d, ['type' => 'A', 'name' => 'neuf', 'content' => '1.0.0.1']);
    expect($op->status)->toBe('queued')->and(Simulator::log(DNS_WRITE))->toBe([]);
    $lock->release();
    $this->travel(3)->minutes();
    $this->artisan('operations:resume');
    expect($op->refresh()->status)->toBe('succeeded')->and(Simulator::log(DNS_WRITE))->toHaveCount(1);
});

it('reprend une opération interrompue, jamais une opération récente ou arrêtée', function (string $status, int $minutes, bool $resumed) {
    $op = add_record(managed($this->ws, 'coupure.test'), ['type' => 'A', 'name' => 'neuf', 'content' => '1.0.0.1']);
    Operation::query()->toBase()->where('id', $op->id)->update(['status' => $status, 'updated_at' => now()->subMinutes($minutes)]);
    Queue::fake();
    $this->artisan('operations:resume');
    $resumed ? Queue::assertPushed(RunOperation::class, 1) : Queue::assertNothingPushed();
})->with([['running', 20, true], ['running', 5, false], ['queued', 3, true], ['queued', 1, false], ['cancelled', 60, false], ['succeeded', 60, false]]);

it('attend après un 429 et n’abandonne qu’après douze essais', function () {
    $d = managed($this->ws, 'quota.test');
    $p = as_user($this->user)->postJson("/domaines/{$d->id}/zone/previsualiser", ['upsert' => [['type' => 'A', 'name' => 'neuf', 'content' => '1.0.0.1']]])->json();
    Simulator::fail('#^POST cloudflare.sim.test/client/v4/zones/.+/dns_records#', 429, 50);
    as_user($this->user)->post("/domaines/{$d->id}/zone/appliquer", ['changes' => $p['changes'], 'target_hash' => $p['target_hash']]);
    $op = Operation::sole();
    expect($op->status)->toBe('waiting')->and(now()->diffInSeconds(step($op, 'dns')->next_attempt_at))->toBeBetween(50, 61);
    // Avant l'échéance, rien n'est renvoyé.
    $this->artisan('operations:resume');
    expect(Simulator::log(DNS_WRITE))->toHaveCount(1);
    expect(advance($op, 10)->status)->toBe('waiting')->and(advance($op)->status)->toBe('failed')->and(Simulator::log(DNS_WRITE))->toHaveCount(12);
});

it('respecte le délai annoncé par le fournisseur', function () {
    Http::fake(['api.cloudflare.com/*' => Http::response(['errors' => [['message' => 'trop']]], 429, ['Retry-After' => '137'])]);
    $c = $this->ws->connections()->create(['provider' => 'cloudflare', 'name' => 'x', 'status' => 'connected', 'credentials' => ['token' => 'jeton-fictif']]);
    try {
        Connectors::cloudflare($c)->zones();
        $this->fail('Le 429 doit remonter.');
    } catch (ApiException $e) {
        expect($e->kind)->toBe('rate_limited')->and($e->retryAfter)->toBe(137)->and($e->transient())->toBeTrue();
    }
});

// --- Achat incertain --------------------------------------------------------------

it('ne renvoie jamais une commande incertaine, même reprise à la main', function () {
    connect($this->ws, 'gandi');
    $config = purchase_config('perdu.test');
    Simulator::fail('#^POST gandi.sim.test/v5/domain/domains$#', 'lost');
    // Le registrar ne montre pas encore la commande.
    Simulator::fail('#^GET gandi.sim.test/v5/domain/domains/perdu.test(/createstatus)?$#', 404, 50);
    $op = launch($this->user, $config);
    as_user($this->user)->post("/operations/{$op->id}/arreter")->assertStatus(409);
    expect(advance($op)->status)->toBe('action_required');
    foreach ([1, 2] as $_) {
        as_user($this->user)->post("/operations/{$op->id}/reprendre");
    }
    expect(Simulator::state()['orders'])->toBe(['perdu.test'])->and($op->refresh()->status)->toBe('action_required');
});

it('relit la commande si le processus est mort juste après l’avoir marquée', function () {
    connect($this->ws, 'gandi');
    config(['domainpilot.purchases_enabled' => false]);
    $op = launch($this->user, purchase_config('coupe.test'));
    config(['domainpilot.purchases_enabled' => true]);
    step($op, 'purchase')->update(['status' => 'running', 'submitted_at' => now()]);
    $op->update(['status' => 'running']);
    RunOperation::dispatchSync($op->id);
    expect(Simulator::state()['orders'])->toBe([])->and($op->refresh()->status)->toBe('waiting');
});

it('n’achète pas un nom pris entre le devis et la commande', function () {
    connect($this->ws, 'gandi');
    $config = purchase_config('pris.test');
    Simulator::set(['taken' => ['pris.test']]);
    $op = launch($this->user, $config);
    expect($op->status)->toBe('failed')->and(step($op, 'purchase')->submitted_at)->toBeNull()->and(Simulator::state()['orders'])->toBe([]);
});

it('achète une seule fois chez Infomaniak malgré une réponse perdue', function () {
    connect($this->ws, 'infomaniak');
    $config = purchase_config('suisse.test', 'infomaniak');
    Simulator::fail('#^POST infomaniak.sim.test/.+/create$#', 'lost');
    $op = launch($this->user, $config);
    expect($op->status)->toBe('waiting')->and(advance($op)->status)->toBe('succeeded')
        ->and(Simulator::state()['orders'])->toBe(['suisse.test'])->and(Domain::sole()->expires_at->isFuture())->toBeTrue();
});

// --- Zones Gandi et Infomaniak ------------------------------------------------------

it('ne remplace qu’une valeur dans un jeu LiveDNS', function () {
    $c = connect($this->ws, 'gandi');
    Simulator::set(['registrar/live.test' => ['expires' => now()->addYear()->toIso8601String(), 'autorenew' => true, 'ns' => ['ns1.gandi.net'], 'ds' => [], 'at' => 'gandi'],
        'livedns/live.test' => ['@/TXT' => ['rrset_name' => '@', 'rrset_type' => 'TXT', 'rrset_ttl' => 3600, 'rrset_values' => ['"garder"', '"ancien"']]]]);
    $d = $this->ws->domains()->create(['fqdn' => 'live.test', 'unicode' => 'live.test', 'dns_id' => $c->id]);
    $d->zone()->create(['connection_id' => $c->id, 'remote_id' => 'live.test', 'status' => 'active', 'complete' => true]);
    $op = add_record($d, ['type' => 'TXT', 'name' => '@', 'content' => 'neuf', 'ttl' => 3600, 'replaces' => ['type' => 'TXT', 'name' => '@', 'content' => 'ancien', 'ttl' => 3600]]);
    expect($op->status)->toBe('succeeded')->and(Simulator::state()['livedns']['live.test']['@/TXT']['rrset_values'])->toBe(['"garder"', '"neuf"']);
});

it('traduit chaque écriture DNS pour Infomaniak', function () {
    $sent = [];
    Http::fake(['api.infomaniak.com/*' => function ($r) use (&$sent) {
        $sent[] = [$r->method(), parse_url($r->url(), PHP_URL_PATH), $r->data()];

        return Http::response(['result' => 'success', 'data' => []]);
    }]);
    $c = $this->ws->connections()->create(['provider' => 'infomaniak', 'name' => 'x', 'status' => 'connected', 'credentials' => ['token' => 'jeton-fictif']]);
    $api = Connectors::dns($c);
    $row = fn (array $r) => Record::make($r)->toArray();
    $api->applyChange('z.test', 'z.test', ['op' => 'create', 'before' => null, 'after' => $row(['type' => 'MX', 'name' => '@', 'content' => 'mx.z.test', 'priority' => 10])]);
    $api->applyChange('z.test', 'z.test', ['op' => 'update', 'before' => $row(['type' => 'TXT', 'name' => 't', 'content' => 'a', 'remote_id' => '7']), 'after' => $row(['type' => 'TXT', 'name' => 't', 'content' => 'b', 'ttl' => 600])]);
    $api->applyChange('z.test', 'z.test', ['op' => 'delete', 'before' => $row(['type' => 'A', 'name' => 'x', 'content' => '1.1.1.1', 'remote_id' => '8']), 'after' => null]);
    expect($sent)->toBe([
        ['POST', '/2/zones/z.test/records', ['target' => '10 mx.z.test', 'ttl' => 3600, 'source' => '.', 'type' => 'MX']],
        ['PUT', '/2/zones/z.test/records/7', ['target' => '"b"', 'ttl' => 600]],
        ['DELETE', '/2/zones/z.test/records/8', []],
    ]);
});

it('signale une entrée masquée par une sous-délégation', function () {
    $issues = ZoneValidator::check([Record::make(['type' => 'NS', 'name' => 'equipe', 'content' => 'ns1.autre.test']), Record::make(['type' => 'A', 'name' => 'app.equipe', 'content' => '1.1.1.1'])]);
    expect($issues)->toHaveCount(1)->and($issues[0])->toMatchArray(['level' => 'warning', 'code' => 'delegated', 'record' => 'A app.equipe']);
});

// --- Trois serveurs (RECETTE 3) --------------------------------------------------------

it('déplace une seule route entre trois serveurs sans toucher aux autres', function () {
    connect($this->ws, 'cloudflare');
    $servers = [];
    foreach (['a' => '1.1.1.1', 'b' => '1.0.0.1', 'c' => '9.9.9.9'] as $k => $ip) {
        dokploy_server("dokploy-{$k}", $ip);
        $servers[$k] = connect($this->ws, 'dokploy', strtoupper($k), "dokploy-{$k}");
    }
    $d = managed($this->ws, 'trois.test', [['type' => 'MX', 'name' => '@', 'content' => 'mx.trois.test', 'priority' => 10]]);
    $h = fn (string $name, string $k) => ['name' => $name, 'target' => 'dokploy', 'connection_id' => $servers[$k]->id, 'service_type' => 'application', 'service_id' => 'app1', 'port' => 3000];
    $on = fn (string $k) => array_column(Simulator::state()['dokploy']["dokploy-{$k}"]['domains'], 'host');
    expect(reconfigure($d, ['hosts' => [$h('@', 'a'), $h('api', 'b'), $h('staging', 'c')], 'services' => ['cloudflare' => true]])->status)->toBe('succeeded')
        ->and([$on('a'), $on('b'), $on('c')])->toBe([['trois.test'], ['api.trois.test'], ['staging.trois.test']]);
    (new SyncConnection($servers['b']->id))->handle();

    $body = config_for('trois.test', ['hosts' => [$h('@', 'a'), $h('api', 'c'), $h('staging', 'c')], 'services' => ['cloudflare' => true]]);
    $plan = as_user($this->user)->postJson("/domaines/{$d->id}/plan", $body)->json();
    expect(array_column($plan['steps'], 'key'))->toBe(['dns', 'host:api'])->and($plan['issues'][0]['message'])->toContain('déjà servi');
    $before = $d->hosts()->where('name', '!=', 'api')->orderBy('id')->get()->makeHidden('updated_at')->toArray();
    expect(reconfigure($d->refresh(), $body)->status)->toBe('succeeded')
        ->and($d->hosts()->where('name', '!=', 'api')->orderBy('id')->get()->makeHidden('updated_at')->toArray())->toBe($before)
        ->and($on('a'))->toBe(['trois.test'])->and($on('c'))->toBe(['staging.trois.test', 'api.trois.test'])
        ->and(Simulator::published('A', 'api.trois.test'))->toBe(['9.9.9.9'])->and(Simulator::published('A', 'trois.test'))->toBe(['1.1.1.1'])
        ->and(Simulator::published('A', 'staging.trois.test'))->toBe(['9.9.9.9'])->and(Simulator::published('MX', 'trois.test'))->toBe(['mx.trois.test']);
});

// --- Google et propagation (RECETTE 5) ---------------------------------------------------

it('attend le TXT de Google puis demande une action après 72 heures', function () {
    connect($this->ws, 'google');
    $d = managed($this->ws, 'lent.test');
    Simulator::fail('#^POST google.sim.test/siteVerification/v1/webResource#', 400, 200);
    $op = reconfigure($d, ['services' => ['cloudflare' => true, 'search_console' => true]]);
    expect($op->status)->toBe('waiting')->and($d->fresh()->service('search_console')->state)->toBe('pending');
    $this->travel(4)->days();
    $this->artisan('operations:resume');
    expect($op->refresh()->status)->toBe('action_required')->and(step($op, 'google')->message)->toContain('72 heures')
        ->and($d->fresh()->service('search_console')->state)->not->toBe('active')->and(Simulator::state()['google']['sites'])->toBe([]);
});

it('signale une autorisation Google révoquée au renouvellement du jeton', function () {
    $g = connect($this->ws, 'google');
    $g->update(['credentials' => ['access_token' => 'vieux', 'refresh_token' => 'actualisation-secrete', 'expires_at' => time() - 10]]);
    $d = managed($this->ws, 'revoque.test');
    $d->setService('search_console', 'active', null, ['connection_id' => $g->id]);
    Http::fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant'], 400)]);
    FetchSearchStats::dispatchSync($d->id, 30);
    expect($g->refresh()->status)->toBe('error')->and($g->last_error)->toContain('révoquée')->not->toContain('actualisation-secrete')
        ->and($d->fresh()->service('search_console')->state)->toBe('error');
});

it('refuse un retour Google sans l’état de la session', function () {
    Http::fake();
    as_user($this->user)->get('/google/retour?state=faux&code=abc')->assertRedirect('/connexions');
    as_user($this->user)->withSession(['google_state' => 'attendu'])->get('/google/retour?state=autre&code=abc')->assertRedirect('/connexions');
    Http::assertNothingSent();
    expect(Connection::count())->toBe(0);
});

// --- Aperçus (RECETTE 6) --------------------------------------------------------------------

it('planifie une capture par format et par jour, sans doublon en file', function () {
    $h = managed($this->ws, 'vue.test')->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1', 'preview_enabled' => true, 'preview_interval' => 24, 'next_preview_at' => now()]);
    Queue::fake();
    $this->artisan('previews:dispatch');
    $this->artisan('previews:dispatch');
    Queue::assertPushed(CapturePreview::class, 2);
    expect(now()->diffInHours($h->refresh()->next_preview_at))->toBeBetween(23.9, 25.1);
    // Même forcée, une capture déjà en file n'est pas doublée.
    as_user($this->user)->post("/domaines/{$h->domain_id}/hotes/{$h->id}/capturer")->assertRedirect();
    Queue::assertPushed(CapturePreview::class, 2);
});

it('ne multiplie pas les captures quand Dokploy répète son webhook', function () {
    dokploy_server();
    $c = connect($this->ws, 'dokploy');
    $h = managed($this->ws, 'repete.test')->hosts()->create(['name' => '@', 'target' => 'dokploy', 'connection_id' => $c->id, 'service_label' => 'site', 'address' => '1.1.1.1', 'preview_enabled' => true, 'next_preview_at' => now()->addDay()]);
    foreach (range(1, 3) as $_) {
        $this->postJson("/api/webhooks/dokploy/{$c->id}/hook-secret", ['status' => 'success', 'applicationName' => 'site'])->assertOk();
    }
    Queue::fake();
    $this->travel(1)->minutes();
    $this->artisan('previews:dispatch');
    $this->artisan('previews:dispatch');
    Queue::assertPushed(CapturePreview::class, 2);
    expect($h->refresh()->next_preview_at->isAfter(now()->addHours(23)))->toBeTrue();
});

it('ne surveille ni ne capture un domaine archivé', function () {
    $d = managed($this->ws, 'range.test');
    $d->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1', 'preview_enabled' => true, 'monitor_enabled' => true, 'next_preview_at' => now(), 'next_check_at' => now()]);
    as_user($this->user)->post("/domaines/{$d->id}/archive")->assertRedirect();
    Queue::fake();
    foreach (['previews:dispatch', 'monitor:dispatch', 'domains:check'] as $command) {
        $this->artisan($command);
    }
    Queue::assertNothingPushed();
    as_user($this->user)->post("/domaines/{$d->id}/archive");
    $this->artisan('monitor:dispatch');
    Queue::assertCount(1);
});

// --- Exploitation courante --------------------------------------------------------------------

it('poursuit les contrôles d’un domaine quand un fournisseur est en panne', function () {
    $gandi = connect($this->ws, 'gandi');
    $d = managed($this->ws, 'panne.test');
    $d->update(['registrar_id' => $gandi->id]);
    Simulator::fail('#gandi.sim.test#', 503, 5);
    Simulator::set(['zones/zone-panne.test/records/ext' => ['id' => 'ext', 'type' => 'A', 'name' => 'ajout.panne.test', 'content' => '1.0.0.9', 'ttl' => 1]]);
    CheckDomain::dispatchSync($d->id);
    expect($d->zone->records()->where('name', 'ajout')->exists())->toBeTrue()->and($d->auditLogs()->where('action', 'dns.drift')->exists())->toBeTrue();
});

it('garde l’état HTTPS fidèle au réglage Cloudflare et journalise l’ancien', function () {
    $d = managed($this->ws, 'reglage.test');
    $d->setService('https_strict', 'active');
    as_user($this->user)->post("/domaines/{$d->id}/cloudflare/reglage", ['key' => 'ssl', 'value' => 'flexible'])->assertSessionHasErrors('value');
    as_user($this->user)->post("/domaines/{$d->id}/cloudflare/reglage", ['key' => 'always_use_https', 'value' => 'off'])->assertSessionHasNoErrors();
    expect($d->fresh()->service('https_strict')->state)->toBe('disabled')->and($d->auditLogs()->where('action', 'cloudflare.setting')->exists())->toBeTrue();
    // Un refus du fournisseur ne change ni l'état local ni le journal.
    $d->setService('https_strict', 'active');
    Simulator::fail('#^PATCH cloudflare.sim.test#', 403);
    as_user($this->user)->from('/')->post("/domaines/{$d->id}/cloudflare/reglage", ['key' => 'always_use_https', 'value' => 'on'])->assertRedirect('/');
    expect($d->auditLogs()->where('action', 'cloudflare.setting')->count())->toBe(1);
});

it('renouvelle le secret Turnstile sans le laisser fuir', function () {
    $d = managed($this->ws, 'widget.test');
    expect(reconfigure($d, ['services' => ['cloudflare' => true, 'turnstile' => true]])->status)->toBe('succeeded');
    $old = $d->fresh()->service('turnstile')->secret;
    // Créé, mais jamais annoncé actif tant que l'application ne l'utilise pas.
    expect($d->fresh()->service('turnstile')->state)->toBe('action_required');
    as_user($this->user)->post("/domaines/{$d->id}/turnstile/rotation")->assertRedirect();
    $new = $d->fresh()->service('turnstile')->secret;
    expect($new)->not->toBe($old)->and($new)->toBe(array_values(Simulator::state()['widgets'])[0]['secret']);
    foreach (['audit_logs', 'operation_steps', 'operations', 'service_states'] as $table) {
        expect(json_encode(DB::table($table)->get()))->not->toContain($old)->not->toContain($new);
    }
    expect(as_user($this->user)->get("/domaines/{$d->id}?onglet=protection")->getContent())->not->toContain($new);
});

it('ne garde que l’empreinte du jeton d’une sonde et le révoque aussitôt', function () {
    as_user($this->user)->post('/parametres/sondes', ['name' => 'Pi'])->assertRedirect();
    $probe = Probe::sole();
    expect($probe->token_hash)->toHaveLength(64)->and(json_encode(DB::table('audit_logs')->get()))->not->toContain('dpp_');
    $probe->update(['token_hash' => hash('sha256', 'dpp_essai')]);
    $this->withToken('dpp_essai')->getJson('/api/sonde/cibles')->assertOk();
    as_user($this->user)->delete("/parametres/sondes/{$probe->id}");
    $this->withToken('dpp_essai')->getJson('/api/sonde/cibles')->assertUnauthorized();
});

it('réserve au propriétaire les actions qu’un éditeur du projet ne doit pas lancer', function () {
    $project = $this->ws->projects()->create(['name' => 'Client']);
    $d = managed($this->ws, 'editeur.test');
    $d->update(['project_id' => $project->id]);
    $h = $d->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1']);
    $op = add_record($d, ['type' => 'A', 'name' => 'neuf', 'content' => '1.0.0.1']);
    $c = $d->zone->connection_id;
    $editor = member($this->ws, $project->id, 'editor');
    foreach ([['put', "/domaines/{$d->id}/configurer"], ['delete', "/domaines/{$d->id}"], ['post', "/domaines/{$d->id}/archive"], ['post', "/domaines/{$d->id}/cloudflare/reglage"], ['post', "/domaines/{$d->id}/turnstile/rotation"], ['post', "/domaines/{$d->id}/hotes/{$h->id}/detacher"],
        ['post', "/domaines/{$d->id}/hotes/{$h->id}/redeployer"], ['post', "/operations/{$op->id}/reprendre"], ['post', "/operations/{$op->id}/arreter"], ['post', "/operations/{$op->id}/etapes/".$op->steps->first()->id.'/approuver'],
        ['post', '/domaines'], ['post', '/domaines/devis'], ['post', '/domaines/import'], ['delete', "/connexions/{$c}"], ['post', "/connexions/{$c}/synchroniser"], ['post', '/parametres/sondes'], ['post', '/parametres/canaux'], ['get', '/google/retour']] as [$method, $url]) {
        expect(as_user($editor)->{$method}($url)->status())->toBe(403, "{$method} {$url}");
    }
    as_user($editor)->get("/operations/{$op->id}")->assertOk();
    as_user(member($this->ws))->get("/operations/{$op->id}")->assertNotFound();
});
