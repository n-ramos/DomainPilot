<?php

use App\Application\Dns\ZoneService;
use App\Application\Operations\RunOperation;
use App\Infrastructure\Demo\Simulator;
use App\Infrastructure\Net\SafeHttp;
use App\Jobs\SyncConnection;
use App\Models\Domain;
use App\Models\Notification;
use App\Models\Operation;

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
    dokploy_server();
    $this->dokploy = connect($this->ws, 'dokploy');
    $this->cf = connect($this->ws, 'cloudflare');
    $this->gandi = connect($this->ws, 'gandi');
});

function host(string $name = '@', array $o = []): array
{
    return $o + ['name' => $name, 'target' => 'dokploy', 'connection_id' => test()->dokploy->id, 'service_type' => 'application', 'service_id' => 'app1', 'port' => 3000];
}

/** Domaine enregistré chez Gandi avec une zone LiveDNS à migrer. */
function at_gandi(string $fqdn, array $sets = [], array $ds = []): void
{
    Simulator::set(["registrar/{$fqdn}" => ['expires' => now()->addYear()->toIso8601String(), 'autorenew' => true, 'ns' => ['ns1.gandi.net'], 'ds' => $ds, 'at' => 'gandi'], "livedns/{$fqdn}" => $sets]);
}

function gandi_set(string $name, string $type, array $values): array
{
    return ['rrset_name' => $name, 'rrset_type' => $type, 'rrset_ttl' => 3600, 'rrset_values' => $values];
}

it('met en place un SaaS complet et conserve la réception existante', function () {
    connect($this->ws, 'resend');
    connect($this->ws, 'google');
    at_gandi('saas.test', ['mx' => gandi_set('@', 'MX', ['10 spool.mail.gandi.net.']), 'spf' => gandi_set('@', 'TXT', ['"v=spf1 include:_mailcust.gandi.net ?all"']), 'k' => gandi_set('gm1._domainkey', 'CNAME', ['gm1.gandimail.net.'])]);
    $this->cf->refresh();
    $op = launch($this->user, config_for('saas.test', ['registrar_id' => $this->gandi->id, 'profile' => 'saas', 'hosts' => [host(), host('www', ['redirect_to' => 'saas.test']), host('app', ['service_type' => 'compose', 'service_id' => 'cmp1', 'compose_service' => 'web'])],
        'services' => ['cloudflare' => true, 'waf' => true, 'https_strict' => true, 'dnssec' => true, 'turnstile' => false, 'search_console' => true, 'monitoring' => true, 'preview' => true, 'alerts' => true],
        'mail' => ['enabled' => true, 'from_address' => 'bonjour@saas.test'], 'sitemap' => 'https://saas.test/sitemap.xml']));
    // Les entrées Resend attendent un accord explicite sur leur diff.
    $dns = step($op, 'resend_dns');
    expect($dns->status)->toBe('action_required')->and($dns->output['diff'])->toHaveCount(3);
    $url = "/operations/{$op->id}/etapes/{$dns->id}/approuver";
    as_user($this->user)->postJson($url, ['hash' => str_repeat('a', 64)])->assertStatus(409);
    as_user($this->user)->post($url, ['hash' => $dns->output['diff_hash']])->assertRedirect();
    $op = advance($op, 3);
    expect($op->steps->where('status', '!=', 'succeeded')->map(fn ($s) => $s->key.' '.$s->status.' '.$s->message)->all())->toBe([]);

    $zone = collect(Simulator::state()['zones'])->firstWhere('name', 'saas.test');
    $has = fn (string $type, string $name) => collect($zone['records'])->where('type', $type)->where('name', $name)->pluck('content')->all();
    expect($has('MX', 'saas.test'))->toBe(['spool.mail.gandi.net'])
        ->and(collect($has('TXT', 'saas.test'))->filter(fn ($v) => str_contains($v, 'v=spf1')))->toHaveCount(1)
        ->and($has('CNAME', 'gm1._domainkey.saas.test'))->toBe(['gm1.gandimail.net'])
        ->and($has('A', 'app.saas.test'))->toBe(['1.1.1.1'])
        ->and($has('TXT', 'resend._domainkey.saas.test'))->toHaveCount(1)
        ->and(collect($zone['records'])->filter(fn ($r) => preg_match('/send\.|_domainkey/', $r['name']) && ($r['proxied'] ?? false)))->toHaveCount(0)
        ->and($zone['settings'])->toMatchArray(['ssl' => 'strict', 'always_use_https' => 'on'])
        ->and(Simulator::state()['registrar']['saas.test']['ns'])->toBe(['ada.ns.cloudflare.com', 'ben.ns.cloudflare.com']);
    $d = Domain::first();
    $mail = $d->mailDomains->first();
    $key = collect(Simulator::state()['resend']['keys'])->firstWhere('token', $mail->key_secret);
    expect($d->state)->toBe('active')->and($mail->status)->toBe('verified')
        ->and($key)->toMatchArray(['permission' => 'sending_access', 'domain_id' => $mail->remote_id])
        ->and($d->hosts->pluck('remote_id')->filter())->toHaveCount(3)
        ->and($d->hosts->where('preview_enabled', true)->pluck('name')->all())->toBe(['@']);
});

it('raccorde une route sans Cloudflare ni email', function () {
    $op = launch($this->user, config_for('simple.test', ['hosts' => [host()]]));
    // DNS externe : les valeurs exactes sont données, rien n'est prétendu fait.
    expect(step($op, 'dns')->output['copy'][0])->toMatchArray(['type' => 'A', 'name' => '@', 'content' => '1.1.1.1'])
        ->and(Simulator::log('#^(POST|PUT|PATCH) (cloudflare|resend|gandi)#'))->toBe([]);
});

it('réserve un domaine externe sans aucun service', function () {
    as_user($this->user)->post('/domaines', config_for('seul.test', ['profile' => 'reserved', 'plan_hash' => as_user($this->user)->postJson('/domaines/plan', config_for('seul.test', ['profile' => 'reserved']))->json('hash')]))->assertRedirect('/domaines/'.Domain::first()->id);
    expect(Domain::first()->state)->toBe('reserved')->and(Operation::count())->toBe(0);
});

it('bloque la délégation tant que l’inventaire n’est pas complet', function () {
    $op = launch($this->user, config_for('ailleurs.test', ['services' => ['cloudflare' => true]]));
    expect(step($op, 'zone_copy')->status)->toBe('action_required')->and(step($op, 'nameservers')->status)->toBe('pending');
    $d = Domain::first();
    as_user($this->user)->post("/domaines/{$d->id}/zone/inventaire", ['content' => "@ 3600 IN MX 10 mx.ailleurs.test.\nwww 3600 IN A 1.1.1.1", 'complete' => false])->assertSessionHasErrors('complete');
    as_user($this->user)->post("/domaines/{$d->id}/zone/inventaire", ['content' => "@ 3600 IN MX 10 mx.ailleurs.test.\nwww 3600 IN A 1.1.1.1", 'complete' => true])->assertSessionHasNoErrors();
    as_user($this->user)->post("/operations/{$op->id}/reprendre/".step($op, 'zone_copy')->id);
    expect(step($op, 'zone_copy')->status)->toBe('succeeded')
        ->and(Simulator::published('MX', 'ailleurs.test'))->toBe(['mx.ailleurs.test'])
        ->and(step($op, 'nameservers')->message)->toContain('ada.ns.cloudflare.com');
});

it('refuse de changer les serveurs de noms tant qu’un DS est publié', function () {
    at_gandi('signe.test', [], [['public_key' => 'x']]);
    $op = launch($this->user, config_for('signe.test', ['registrar_id' => $this->gandi->id, 'services' => ['cloudflare' => true]]));
    expect(step($op, 'nameservers')->message)->toContain('DS')
        ->and(Simulator::state()['registrar']['signe.test']['ns'])->toBe(['ns1.gandi.net']);
});

it('publie le DS et attend la validation réelle', function () {
    $d = managed($this->ws, 'dnssec.test');
    at_gandi('dnssec.test');
    $d->update(['registrar_id' => $this->gandi->id]);
    $plan = as_user($this->user)->postJson("/domaines/{$d->id}/plan", $c = config_for('dnssec.test', ['registrar_id' => $this->gandi->id, 'services' => ['cloudflare' => true, 'dnssec' => true]]))->json();
    as_user($this->user)->put("/domaines/{$d->id}/configurer", $c + ['plan_hash' => $plan['hash']])->assertSessionHasNoErrors();
    $op = Operation::first();
    expect($op->status)->toBe('waiting')->and($d->refresh()->service('dnssec')->state)->toBe('pending');
    advance($op);
    expect($d->refresh()->service('dnssec')->state)->toBe('active');
});

it('reprend après un échec sans dupliquer la zone ni la route', function () {
    at_gandi('reprise.test');
    Simulator::fail('#^POST dokploy.sim.test/api/domain.create#', 403);
    $op = launch($this->user, config_for('reprise.test', ['registrar_id' => $this->gandi->id, 'hosts' => [host()], 'services' => ['cloudflare' => true]]));
    expect(step($op, 'host:@')->status)->toBe('failed')->and(step($op, 'cf_zone')->status)->toBe('succeeded')->and(step($op, 'ns_wait')->status)->toBe('succeeded');
    as_user($this->user)->post("/operations/{$op->id}/reprendre");
    expect($op->refresh()->status)->toBe('succeeded')
        ->and(Simulator::log('#^POST cloudflare.sim.test/client/v4/zones$#'))->toHaveCount(1)
        ->and(Simulator::state()['dokploy']['dokploy']['domains'])->toHaveCount(1);
});

it('réutilise la route créée quand la réponse de Dokploy a été perdue', function () {
    Simulator::fail('#^POST dokploy.sim.test/api/domain.create#', 'lost');
    $d = managed($this->ws, 'perte.test');
    $plan = as_user($this->user)->postJson("/domaines/{$d->id}/plan", $c = config_for('perte.test', ['hosts' => [host()], 'services' => ['cloudflare' => true]]))->json();
    as_user($this->user)->put("/domaines/{$d->id}/configurer", $c + ['plan_hash' => $plan['hash']]);
    advance(Operation::first());
    expect(Simulator::state()['dokploy']['dokploy']['domains'])->toHaveCount(1)->and($d->hosts()->first()->remote_id)->not->toBeNull();
});

it('demande un accord avant de remplacer une entrée existante', function () {
    $d = managed($this->ws, 'occupe.test', [['type' => 'A', 'name' => '@', 'content' => '8.8.8.8']]);
    $plan = as_user($this->user)->postJson("/domaines/{$d->id}/plan", $c = config_for('occupe.test', ['hosts' => [host()], 'services' => ['cloudflare' => true]]))->json();
    as_user($this->user)->put("/domaines/{$d->id}/configurer", $c + ['plan_hash' => $plan['hash']]);
    $op = Operation::first();
    expect(step($op, 'dns')->status)->toBe('action_required')->and(Simulator::published('A', 'occupe.test'))->toBe(['8.8.8.8']);
    as_user($this->user)->post("/operations/{$op->id}/etapes/".step($op, 'dns')->id.'/approuver', ['hash' => step($op, 'dns')->output['diff_hash']]);
    expect(Simulator::published('A', 'occupe.test'))->toBe(['1.1.1.1'])->and($op->refresh()->status)->toBe('succeeded');
});

it('laisse le mode SSL intact si le certificat d’origine est refusé', function () {
    $d = managed($this->ws, 'tls.test');
    $this->mock(SafeHttp::class)->shouldReceive('originCertificateError')->andReturn('certificat refusé.');
    $plan = as_user($this->user)->postJson("/domaines/{$d->id}/plan", $c = config_for('tls.test', ['hosts' => [host()], 'services' => ['cloudflare' => true, 'https_strict' => true]]))->json();
    as_user($this->user)->put("/domaines/{$d->id}/configurer", $c + ['plan_hash' => $plan['hash']]);
    expect(step(Operation::first(), 'https')->status)->toBe('waiting')
        ->and(collect(Simulator::state()['zones'])->firstWhere('name', 'tls.test')['settings']['ssl'])->toBe('full');
});

it('ajoute la règle WAF sans écraser les règles existantes', function () {
    $d = managed($this->ws, 'waf.test');
    Simulator::set(['zones/zone-waf.test/rules' => [['id' => 'x', 'action' => 'block', 'expression' => 'ip.src eq 9.9.9.9', 'description' => 'Ma règle']]]);
    $plan = as_user($this->user)->postJson("/domaines/{$d->id}/plan", $c = config_for('waf.test', ['services' => ['cloudflare' => true, 'waf' => true]]))->json();
    as_user($this->user)->put("/domaines/{$d->id}/configurer", $c + ['plan_hash' => $plan['hash']]);
    expect(array_column(Simulator::state()['zones']['zone-waf.test']['rules'], 'description'))->toBe(['Ma règle', 'DomainPilot · fichiers sensibles']);
});

it('active le proxy des sites du plan et garde la messagerie en direct', function () {
    $d = managed($this->ws, 'proxy.test', [['type' => 'A', 'name' => '@', 'content' => '1.1.1.1'], ['type' => 'A', 'name' => 'mail', 'content' => '1.1.1.1'], ['type' => 'A', 'name' => 'autre', 'content' => '1.1.1.1']]);
    $d->hosts()->create(['name' => 'mail', 'target' => 'external', 'address' => '1.1.1.1']);
    $c = config_for('proxy.test', ['hosts' => [host()], 'services' => ['cloudflare' => true, 'waf' => true]]);
    $plan = as_user($this->user)->postJson("/domaines/{$d->id}/plan", $c)->json();
    expect(collect($plan['steps'])->firstWhere('key', 'proxy')['detail'])->toContain('proxy.test')->not->toContain('mail.proxy.test');
    as_user($this->user)->put("/domaines/{$d->id}/configurer", $c + ['plan_hash' => $plan['hash']]);
    $proxied = fn () => collect(Simulator::state()['zones']['zone-proxy.test']['records'])->where('proxied', true)->pluck('name')->values()->all();
    expect(Operation::sole()->status)->toBe('succeeded')->and($proxied())->toBe(['proxy.test'])
        ->and($d->fresh()->service('waf')->only('state', 'message'))->toBe(['state' => 'active', 'message' => 'Sites protégés : 1 sur 2. Les autres ne passent pas par Cloudflare.']);

    // Proxy coupé chez Cloudflare : l'état suit à la lecture suivante, et l'assistant le repropose.
    $id = collect(Simulator::state()['zones']['zone-proxy.test']['records'])->search(fn ($r) => $r['name'] === 'proxy.test');
    Simulator::set(["zones/zone-proxy.test/records/{$id}/proxied" => false]);
    app(ZoneService::class)->sync($d->fresh()->zone);
    expect($d->fresh()->service('waf')->state)->toBe('action_required');
    $plan = as_user($this->user)->postJson("/domaines/{$d->id}/plan", $c)->json();
    expect(array_column($plan['steps'], 'key'))->toBe(['proxy']);
});

it('ne met pas le proxy devant un site sans certificat ou en SSL Flexible', function () {
    $d = managed($this->ws, 'boucle.test', [['type' => 'A', 'name' => '@', 'content' => '1.1.1.1']]);
    Simulator::set(['zones/zone-boucle.test/settings/ssl' => 'flexible']);
    $plan = as_user($this->user)->postJson("/domaines/{$d->id}/plan", $c = config_for('boucle.test', ['hosts' => [host()], 'services' => ['cloudflare' => true, 'waf' => true]]))->json();
    as_user($this->user)->put("/domaines/{$d->id}/configurer", $c + ['plan_hash' => $plan['hash']]);
    $op = Operation::sole();
    expect(step($op, 'proxy')->status)->toBe('action_required')->and($d->fresh()->proxied($d->hosts()->first()))->toBeFalse()
        ->and($d->fresh()->service('waf')->state)->toBe('action_required');
    $this->mock(SafeHttp::class)->shouldReceive('originCertificateError')->andReturn('certificat refusé.');
    as_user($this->user)->post("/operations/{$op->id}/reprendre");
    expect(step($op, 'proxy')->status)->toBe('waiting');
});

it('garde le proxy d’un site dont la cible change', function () {
    $d = managed($this->ws, 'garde.test', [['type' => 'A', 'name' => '@', 'content' => '8.8.8.8', 'proxied' => true]]);
    $plan = as_user($this->user)->postJson("/domaines/{$d->id}/plan", $c = config_for('garde.test', ['hosts' => [host()], 'services' => ['cloudflare' => true]]))->json();
    as_user($this->user)->put("/domaines/{$d->id}/configurer", $c + ['plan_hash' => $plan['hash']]);
    $op = Operation::sole();
    as_user($this->user)->post("/operations/{$op->id}/etapes/".step($op, 'dns')->id.'/approuver', ['hash' => step($op, 'dns')->output['diff_hash']]);
    expect(array_values(Simulator::state()['zones']['zone-garde.test']['records'])[0])->toMatchArray(['content' => '1.1.1.1', 'proxied' => true]);
});

it('n’active jamais Search Console pour un staging', function () {
    connect($this->ws, 'google');
    $plan = as_user($this->user)->postJson('/domaines/plan', config_for('recette.test', ['profile' => 'staging', 'environment' => 'staging', 'services' => ['search_console' => true]]))->json();
    expect($plan['blocked'])->toBeTrue();
});

it('importe depuis plusieurs sources sans doublon ni écriture distante', function () {
    at_gandi('existant.test', ['a' => gandi_set('@', 'A', ['1.1.1.1'])]);
    Simulator::set(['zones/z9' => Simulator::zone('z9', 'existant.test', 'active'), 'dokploy/dokploy/domains' => ['d1' => ['domainId' => 'd1', 'applicationId' => 'app1', 'host' => 'app.existant.test', 'path' => '/', 'port' => 3000, 'https' => true, 'certificateType' => 'letsencrypt']]]);
    foreach ([$this->cf, $this->gandi, $this->dokploy] as $c) {
        (new SyncConnection($c->id))->handle();
    }
    $before = count(Simulator::log('#^(POST|PUT|PATCH|DELETE)#'));
    foreach ([1, 2] as $_) {
        as_user($this->user)->post('/domaines/import', ['domains' => ['existant.test', 'EXISTANT.test.']])->assertRedirect();
    }
    $d = Domain::sole();
    expect($d->registrar_id)->toBe($this->gandi->id)->and($d->dns_id)->toBe($this->cf->id)->and($d->hosts->sole()->name)->toBe('app')
        ->and(count(Simulator::log('#^(POST|PUT|PATCH|DELETE)#')))->toBe($before)->and(app(ZoneService::class)->isRemote($d->zone))->toBeTrue();
});

it('retire une fiche sans supprimer la moindre ressource distante', function () {
    $d = managed($this->ws, 'fiche.test');
    $before = count(Simulator::log('#^(POST|PUT|PATCH|DELETE)#'));
    as_user($this->user)->delete("/domaines/{$d->id}", ['confirm' => 'autre.test'])->assertSessionHasErrors('confirm');
    as_user($this->user)->delete("/domaines/{$d->id}", ['confirm' => 'fiche.test'])->assertRedirect('/domaines');
    expect(Domain::count())->toBe(0)->and(count(Simulator::log('#^(POST|PUT|PATCH|DELETE)#')))->toBe($before);
});

it('détache une route Dokploy en laissant l’application', function () {
    $op = launch($this->user, config_for('detache.test', ['hosts' => [host()]]));
    as_user($this->user)->post("/operations/{$op->id}/etapes/".step($op, 'dns')->id.'/approuver');
    $h = Domain::first()->hosts()->first();
    as_user($this->user)->post("/domaines/{$h->domain_id}/hotes/{$h->id}/detacher", ['remote' => true])->assertRedirect();
    $s = Simulator::state()['dokploy']['dokploy'];
    expect($s['domains'])->toBe([])->and($s['services'])->toHaveCount(2);
});

it('ne modifie que les variables approuvées et signale une dérive', function () {
    $d = managed($this->ws, 'env.test');
    $h = $d->hosts()->create(['name' => '@', 'target' => 'dokploy', 'connection_id' => $this->dokploy->id, 'service_type' => 'application', 'service_id' => 'app1', 'service_label' => 'site']);
    $d->setService('turnstile', 'action_required', null, ['sitekey' => '0x4AAA'], 'secret-turnstile-xyz');
    $body = as_user($this->user)->postJson("/domaines/{$d->id}/hotes/{$h->id}/environnement", ['keys' => ['APP_URL', 'TURNSTILE_SECRET_KEY']])->assertOk();
    expect($body->getContent())->not->toContain('secret-turnstile-xyz')->not->toContain('garder');
    as_user($this->user)->post("/domaines/{$d->id}/hotes/{$h->id}/environnement/appliquer", ['keys' => ['APP_URL', 'TURNSTILE_SECRET_KEY'], 'fingerprint' => $body->json('fingerprint'), 'redeploy' => true]);
    $s = fn () => Simulator::state()['dokploy']['dokploy'];
    expect($s()['services']['app1']['env'])->toBe("APP_NAME=Site\nSECRET_X=garder\nAPP_URL=https://env.test\nTURNSTILE_SECRET_KEY=secret-turnstile-xyz");
    expect(advance(Operation::latest('id')->first())->status)->toBe('succeeded')->and($s()['deployments']['app1'])->toHaveCount(1)->and($s()['deployments']['cmp1'])->toBe([]);
});

it('lit l’expiration chez le registrar et ne déclare pas « réservé » un site en service', function () {
    at_gandi('vitrine.test');
    // DNS externe : l'étape DNS attend une action, puis la route est posée.
    $op = launch($this->user, config_for('vitrine.test', ['registrar_id' => $this->gandi->id, 'hosts' => [host()]]));
    $d = Domain::first();
    expect($d->expires_at)->not->toBeNull()->and($d->auto_renew)->toBeTrue()->and($d->state)->toBe('pending');
    as_user($this->user)->post("/operations/{$op->id}/etapes/".step($op, 'dns')->id.'/approuver')->assertRedirect();
    expect(advance($op, 2)->status)->toBe('succeeded')->and($d->refresh()->state)->toBe('active');
});

function elsewhere(string $address, string $name = '@'): array
{
    return ['name' => $name, 'target' => 'external', 'address' => $address];
}

it('demande un accord même quand la route et l’entrée remplacée sont toutes deux manuelles', function () {
    $d = managed($this->ws, 'manuel.test', [['type' => 'A', 'name' => '@', 'content' => '9.9.9.9']]);
    $op = reconfigure($d, ['hosts' => [elsewhere('8.8.8.8')], 'services' => ['cloudflare' => true]]);
    expect(step($op, 'dns')->status)->toBe('action_required')->and(Simulator::published('A', 'manuel.test'))->toBe(['9.9.9.9']);
});

it('refuse un nom d’hôte à la racine s’il effaçait les MX et le SPF', function () {
    $d = managed($this->ws, 'racine.test', [['type' => 'A', 'name' => '@', 'content' => '9.9.9.9'], ['type' => 'MX', 'name' => '@', 'content' => 'mx.pro.test', 'priority' => 10], ['type' => 'TXT', 'name' => '@', 'content' => '"v=spf1 -all"']]);
    $plan = as_user($this->user)->postJson("/domaines/{$d->id}/plan", config_for('racine.test', ['hosts' => [elsewhere('cible.hebergeur.test')], 'services' => ['cloudflare' => true]]))->json();
    expect($plan['blocked'])->toBeTrue()->and($plan['issues'][0]['message'])->toContain('MX, TXT');
});

it('ne copie pas une ancienne zone du registrar quand le DNS est servi ailleurs', function () {
    at_gandi('ailleurs.test', ['w' => gandi_set('@', 'A', ['217.70.184.38'])]);
    Simulator::set(['registrar/ailleurs.test/ns' => ['dns1.ovh.test']]);
    $op = launch($this->user, config_for('ailleurs.test', ['registrar_id' => $this->gandi->id, 'services' => ['cloudflare' => true]]));
    expect(step($op, 'zone_copy')->status)->toBe('action_required')->and(step($op, 'zone_copy')->output['needs_import'])->toBeTrue()
        ->and(Simulator::state()['registrar']['ailleurs.test']['ns'])->toBe(['dns1.ovh.test']);
    // L'export confirmé débloque la suite, alors que le registrar reste relié.
    as_user($this->user)->post('/domaines/'.Domain::sole()->id.'/zone/inventaire', ['content' => '@ 3600 IN A 1.0.0.1', 'complete' => true])->assertSessionHasNoErrors();
    as_user($this->user)->post("/operations/{$op->id}/reprendre");
    expect(step($op, 'zone_copy')->status)->toBe('succeeded')->and(Simulator::published('A', 'ailleurs.test'))->toBe(['1.0.0.1']);
});

it('prévient d’une étape à valider pendant qu’une autre attend, et de nouveau après chaque arrêt', function () {
    connect($this->ws, 'resend');
    at_gandi('masque.test');
    Simulator::fail('#^GET cloudflare.sim.test/client/v4/zones/[^/]+$#', 503, 50);
    $op = launch($this->user, config_for('masque.test', ['registrar_id' => $this->gandi->id, 'services' => ['cloudflare' => true], 'mail' => ['enabled' => true]]));
    expect($op->status)->toBe('waiting')->and(step($op, 'resend_dns')->status)->toBe('action_required')->and(Notification::where('kind', 'action')->count())->toBe(1);
    as_user($this->user)->get('/')->assertInertia(fn ($p) => $p->where('metrics.actions', 1));
    // L'attente se poursuit sans rappeler la même étape ; un nouvel arrêt, lui, prévient.
    advance($op);
    expect(Notification::where('kind', 'action')->count())->toBe(1);
    as_user($this->user)->post("/operations/{$op->id}/reprendre/".step($op, 'resend_dns')->id);
    expect(Notification::where('kind', 'action')->count())->toBe(2);
});

it('ne compte que les pannes consécutives, pas les relectures d’une attente normale', function () {
    at_gandi('lent.test');
    $op = launch($this->user, config_for('lent.test', ['registrar_id' => $this->gandi->id, 'services' => ['cloudflare' => true]]));
    step($op, 'ns_wait')->update(['status' => 'waiting', 'attempts' => 20, 'next_attempt_at' => now()]);
    $op->update(['status' => 'waiting']);
    Simulator::fail('#^GET cloudflare.sim.test/client/v4/zones/[^/]+$#', 503);
    expect(advance($op)->status)->toBe('waiting')->and(step($op, 'ns_wait')->output['transient'])->toBe(1)
        ->and(advance($op)->status)->toBe('succeeded')->and(step($op, 'ns_wait')->output['transient'])->toBe(0);
});

it('surveille et capture un site ajouté sans rallumer ceux coupés à la main', function () {
    $d = managed($this->ws, 'suivi.test');
    $d->update(['services' => ['cloudflare' => true, 'monitoring' => true, 'preview' => true]]);
    $d->hosts()->createMany([host('@', ['monitor_enabled' => true, 'certificate' => 'letsencrypt', 'address' => '1.1.1.1']), host('coupe', ['certificate' => 'letsencrypt', 'address' => '1.1.1.1', 'monitor_enabled' => false])]);
    $op = reconfigure($d, ['hosts' => [host(), host('coupe'), host('app')], 'services' => ['cloudflare' => true, 'monitoring' => true, 'preview' => true]]);
    expect($op->status)->toBe('succeeded')->and($d->hosts()->pluck('monitor_enabled', 'name')->all())->toBe(['@' => true, 'app' => true, 'coupe' => false])
        ->and($d->hosts()->where('preview_enabled', true)->pluck('name')->all())->toBe(['app']);
});

it('retire aussi la route locale quand le détachement aboutit à la reprise', function () {
    Simulator::set(['dokploy/dokploy/domains' => ['d1' => ['domainId' => 'd1', 'applicationId' => 'app1', 'host' => 'det.test', 'path' => '/']]]);
    $d = managed($this->ws, 'det.test');
    $d->update(['state' => 'active']);
    $h = $d->hosts()->create(host('@', ['remote_id' => 'd1', 'monitor_enabled' => true]));
    Simulator::fail('#^POST dokploy.sim.test/api/domain.delete#', 503);
    as_user($this->user)->post("/domaines/{$d->id}/hotes/{$h->id}/detacher", ['remote' => true]);
    $op = Operation::sole();
    expect($op->status)->toBe('waiting')->and($d->hosts()->count())->toBe(1);
    expect(advance($op)->status)->toBe('succeeded')->and($d->hosts()->count())->toBe(0)->and($d->refresh()->state)->toBe('reserved')
        ->and($d->auditLogs()->where('action', 'host.detached')->count())->toBe(1);
});

it('n’approuve rien sur une opération arrêtée', function () {
    $d = managed($this->ws, 'arret.test', [['type' => 'A', 'name' => '@', 'content' => '8.8.8.8']]);
    $op = reconfigure($d, ['hosts' => [host()], 'services' => ['cloudflare' => true]]);
    as_user($this->user)->post("/operations/{$op->id}/arreter")->assertSessionHasNoErrors();
    $s = step($op, 'dns');
    as_user($this->user)->post("/operations/{$op->id}/etapes/{$s->id}/approuver", ['hash' => $s->output['diff_hash']])->assertStatus(409);
    expect($op->refresh()->status)->toBe('cancelled')->and(Simulator::published('A', 'arret.test'))->toBe(['8.8.8.8']);
});

it('ne redéploie qu’une fois quand on reprend une attente, et retente un refus 429', function (?int $refused, int $before) {
    $d = managed($this->ws, 'depl.test');
    $h = $d->hosts()->create(host('@', ['service_label' => 'site']));
    if ($refused) {
        Simulator::fail('#^POST dokploy.sim.test/api/application.redeploy#', $refused);
    }
    as_user($this->user)->post("/domaines/{$d->id}/hotes/{$h->id}/redeployer");
    $op = Operation::sole();
    $count = fn () => count(Simulator::state()['dokploy']['dokploy']['deployments']['app1']);
    expect($op->status)->toBe('waiting')->and($count())->toBe($before);
    as_user($this->user)->post("/operations/{$op->id}/reprendre");
    expect($count())->toBe(1);
    expect(advance($op, 2)->status)->toBe('succeeded')->and($count())->toBe(1);
})->with([[null, 1], [429, 0]]);

it('garde dans l’historique l’inventaire local remplacé par la zone Cloudflare', function () {
    $d = $this->ws->domains()->create(['fqdn' => 'loc.test', 'unicode' => 'loc.test']);
    $zone = app(ZoneService::class)->for($d);
    $zone->records()->create(['type' => 'MX', 'name' => '@', 'content' => 'mx.pro.test', 'ttl' => 1, 'priority' => 10]);
    reconfigure($d, ['services' => ['cloudflare' => true]]);
    expect($zone->versions()->where('reason', 'like', 'Avant passage à%')->sole()->records[0]['content'])->toBe('mx.pro.test');
});

it('demande un accord avant de remplacer une route Dokploy modifiée ailleurs', function () {
    $d = managed($this->ws, 'route.test');
    $c = ['hosts' => [host()], 'services' => ['cloudflare' => true]];
    expect(reconfigure($d, $c)->status)->toBe('succeeded');
    $id = $d->hosts()->sole()->remote_id;
    $port = fn () => Simulator::state()['dokploy']['dokploy']['domains'][$id]['port'];
    // Changement fait ici : la route distante est restée telle que lue, aucun accord de plus.
    expect(reconfigure($d->refresh(), ['hosts' => [host('@', ['port' => 4000])]] + $c)->status)->toBe('succeeded')->and($port())->toBe(4000);
    Simulator::set(["dokploy/dokploy/domains/{$id}/port" => 8080]);
    $op = reconfigure($d->refresh(), ['hosts' => [host('@', ['port' => 5000])]] + $c);
    $s = step($op, 'host:@');
    expect($s->status)->toBe('action_required')->and($s->message)->toContain('port 8080')->toContain('port 5000')->and($port())->toBe(8080);
    // Un accord donné pour un autre état de la route ne vaut rien.
    $s->update(['status' => 'pending', 'input' => ['approved_hash' => str_repeat('0', 64)] + $s->input]);
    $op->update(['status' => 'queued']);
    RunOperation::dispatchSync($op->id);
    expect(step($op, 'host:@')->status)->toBe('action_required')->and($port())->toBe(8080);
    $s->refresh();
    as_user($this->user)->post("/operations/{$op->id}/etapes/{$s->id}/approuver", ['hash' => $s->output['diff_hash']]);
    expect($op->refresh()->status)->toBe('succeeded')->and($port())->toBe(5000);
});

it('applique la même règle au nom d’expéditeur dans l’assistant', function () {
    as_user($this->user)->postJson('/domaines/plan', config_for('nom.test', ['mail' => ['enabled' => true, 'from_name' => 'a@b.test']]))->assertJsonValidationErrors('mail.from_name');
});

it('montre dans l’accord que HTTPS serait coupé dans Dokploy', function () {
    $d = managed($this->ws, 'tls.test');
    $c = ['hosts' => [host('@', ['certificate' => 'none'])], 'services' => ['cloudflare' => true]];
    expect(reconfigure($d, $c)->status)->toBe('succeeded');
    $id = $d->hosts()->sole()->remote_id;
    Simulator::set(["dokploy/dokploy/domains/{$id}/https" => true]);
    $s = step(reconfigure($d->refresh(), ['hosts' => [host('@', ['certificate' => 'none', 'port' => 4000])]] + $c), 'host:@');
    expect($s->status)->toBe('action_required')->and($s->message)->toContain('port 3000, HTTPS')->toContain('port 4000, sans HTTPS')
        ->and(Simulator::state()['dokploy']['dokploy']['domains'][$id]['https'])->toBeTrue();
});

it('prévient au déplacement d’une route même si l’inventaire date', function () {
    dokploy_server('dokploy-b', '1.0.0.1');
    $b = connect($this->ws, 'dokploy', 'B', 'dokploy-b');
    $d = managed($this->ws, 'move.test');
    reconfigure($d, ['hosts' => [host('api')], 'services' => ['cloudflare' => true]]);
    $plan = fn () => as_user($this->user)->postJson("/domaines/{$d->id}/plan", config_for('move.test', ['hosts' => [host('api', ['connection_id' => $b->id])], 'services' => ['cloudflare' => true]]))->json('issues');
    expect($plan())->toHaveCount(1)->and($plan()[0]['message'])->toContain('déjà servi');
    (new SyncConnection($this->dokploy->id))->handle();
    expect($plan())->toHaveCount(1);
});
