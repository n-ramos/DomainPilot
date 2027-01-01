<?php

use App\Application\Discovery;
use App\Application\EnvFile;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Coolify\Coolify;
use App\Infrastructure\Demo\Simulator;
use App\Jobs\SyncConnection;
use App\Models\Domain;
use App\Models\Operation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspaces()->sole();
});

/** @param array<string, mixed> $app @param array<string, mixed> $server */
function coolify(array $app = [], array $server = []): Coolify
{
    $base = fn (string $name) => ['kind' => 'applications', 'build_pack' => 'nixpacks', 'name' => $name, 'project' => 'Client', 'status' => 'running:healthy', 'urls' => ['' => []], 'envs' => [], 'deployments' => []];
    Simulator::set(['coolify/coolify' => $server + ['ip' => '1.1.1.1', 'resources' => [
        'app1' => $app + ['urls' => ['' => ['https://autre.test:3000', 'https://www.autre.test:3000/api']]] + $base('site'),
        'app2' => ['status' => 'exited:unhealthy'] + $base('second'),
        'cmp1' => ['build_pack' => 'dockercompose', 'urls' => ['web-app' => ['https://pile.test:8080'], 'worker' => []]] + $base('pile'),
        'svc1' => ['kind' => 'services', 'urls' => ['front' => ['https://outil.test:8000'], 'back' => []]] + $base('outil'),
    ]]]);

    return Connectors::platform(connect(test()->ws, 'coolify'));
}

/** @return array<string, list<string>> */
function urls_of(string $uuid): array
{
    return Simulator::state()['coolify']['coolify']['resources'][$uuid]['urls'];
}

/** @param array<string, mixed> $o @return array<string, mixed> */
function route_to(array $o = []): array
{
    return $o + ['name' => '@', 'target' => 'coolify', 'connection_id' => test()->ws->connection('coolify')->id, 'service_type' => 'application', 'service_id' => 'applications/app1', 'port' => 3000, 'path' => '/', 'certificate' => 'letsencrypt'];
}

/** @param array<string, mixed> $o */
function wanted(string $host, array $o = []): array
{
    return $o + ['host' => $host, 'path' => '/', 'port' => 3000, 'https' => true, 'certificateType' => 'letsencrypt'];
}

// --- lecture

it('lit serveurs, applications et services Compose', function () {
    coolify();
    $c = $this->ws->connection('coolify');
    expect($c)->status->toBe('connected')->and($c->meta['version'])->toBe('4.7.13')
        ->and($c->inventory['servers'])->toBe([['id' => 'srv1', 'name' => 'localhost', 'ip' => '1.1.1.1']])
        ->and(collect($c->inventory['services'])->pluck('type', 'id')->all())->toBe(['applications/app1' => 'application', 'applications/app2' => 'application', 'applications/cmp1' => 'compose', 'services/svc1' => 'compose'])
        ->and(collect($c->inventory['services'])->pluck('status')->all())->toBe(['done', 'idle', 'done', 'done'])
        ->and($c->inventory['services'][0])->project->toBe('Client')->server_id->toBe('srv1');
    // Le port d'une application n'est pas relu : la clé manque. Celui d'un service l'est.
    expect($c->inventory['services'][0]['domains'][0])->host->toBe('autre.test')->not->toHaveKey('port')
        ->and($c->inventory['services'][2]['domains'][0])->service->toBe('web-app')
        ->and($c->inventory['services'][3]['domains'][0]['port'])->toBe(8000);
});

it('annonce les variables masquées sans read:sensitive', function () {
    coolify(server: ['sensitive' => false]);
    $c = $this->ws->connection('coolify');
    expect($c->can('environment'))->toBeFalse()->and($c->capabilities['environment']['note'])->toContain('read:sensitive')->and($c->can('domains'))->toBeTrue();
});

it('ne prend pas une page web pour un compte vide', function () {
    Http::fake(['coolify.example.com/*' => Http::response('<html></html>')]);
    $c = $this->ws->connections()->create(['provider' => 'coolify', 'name' => 'C', 'status' => 'unknown', 'base_url' => 'https://coolify.example.com', 'credentials' => ['token' => 'x']]);
    (new SyncConnection($c->id))->handle();
    expect($c->refresh())->status->toBe('error')->last_error->toContain('Vérifie l’adresse');
});

it('annonce un compte sans application et une adresse de serveur privée', function () {
    Http::fake(fn ($r) => Http::response(str_ends_with($r->url(), '/servers') ? [['uuid' => 's', 'name' => 'n', 'ip' => 'host.docker.internal']] : (str_ends_with($r->url(), '/version') ? 'page' : [])));
    $c = $this->ws->connections()->create(['provider' => 'coolify', 'name' => 'C', 'status' => 'unknown', 'base_url' => 'https://coolify.example.com', 'credentials' => ['token' => 'x']]);
    (new SyncConnection($c->id))->handle();
    expect($c->refresh())->status->toBe('connected')->and($c->can('environment'))->toBeFalse()->and($c->inventory['servers'][0]['ip'])->toBeNull()->and($c->meta)->not->toHaveKey('version');
});

it('retire le chemin de l’API d’une adresse collée', function () {
    as_user($this->user)->post('/connexions', ['provider' => 'coolify', 'name' => 'Coolify', 'base_url' => 'https://coolify.sim.test/api/v1/', 'token' => 'sim-token']);
    expect($this->ws->connection('coolify'))->base_url->toBe('https://coolify.sim.test')->and($this->ws->connection('coolify')->credentials)->toHaveKey('hook');
});

it('relie un site existant sans inventer son port', function () {
    coolify(['urls' => ['' => ['https://suivi.test:3000']]]);
    $d = $this->ws->domains()->create(['fqdn' => 'suivi.test', 'unicode' => 'suivi.test']);
    $this->ws->update(['settings' => ['auto_sync' => true]]);
    app(Discovery::class)->after($this->ws->connection('coolify'));
    expect($d->hosts()->sole())->target->toBe('coolify')->port->toBeNull()->service_id->toBe('applications/app1')->remote_id->not->toBeNull();
    // Un port saisi ici survit à la synchronisation suivante.
    $d->hosts()->sole()->update(['port' => 3000]);
    app(Discovery::class)->after($this->ws->connection('coolify'));
    expect($d->hosts()->sole()->port)->toBe(3000);
});

// --- routes

it('ajoute une route sans toucher aux autres domaines', function () {
    coolify();
    managed($this->ws, 'neuf.test');
    $op = reconfigure(Domain::firstWhere('fqdn', 'neuf.test'), ['hosts' => [route_to()]]);
    $step = step($op, 'host:@');
    expect($step)->status->toBe('succeeded')->message->toContain('Redéploie')
        ->and(urls_of('app1'))->toBe(['' => ['https://autre.test:3000', 'https://www.autre.test:3000/api', 'https://neuf.test:3000']])
        ->and(Domain::firstWhere('fqdn', 'neuf.test')->hosts()->sole())->target->toBe('coolify')->port->toBe(3000)
        ->and(Simulator::log('#POST .*/deploy$#'))->toBe([]);
});

it('remplace en place, garde l’ordre et reconnaît http et https', function () {
    $api = coolify(['urls' => ['' => ['http://a.test:3000', 'https://a.test:3000', 'https://b.test:3000']]]);
    [$a] = $api->domains('application', 'applications/app1');
    expect($a['https'])->toBeTrue()->and($api->domains('application', 'applications/app1'))->toHaveCount(2);
    $id = $api->attach('application', 'applications/app1', wanted('a.test', ['port' => 4000, 'https' => false, 'certificateType' => 'none']), $a);
    expect(urls_of('app1')[''])->toBe(['http://a.test:4000', 'https://b.test:3000'])->and($id)->toBe($a['domainId']);
});

it('écrit chez un service Compose et une application Compose', function (string $id, string $from, string $to) {
    $api = coolify();
    [$old] = $api->domains('compose', $id);
    $api->attach('compose', $id, wanted('neuf.test', ['serviceName' => $to, 'path' => '/v1']), null);
    expect(urls_of(explode('/', $id)[1])[$to])->toBe(['https://neuf.test:3000/v1'])->and(urls_of(explode('/', $id)[1])[$from])->toHaveCount(1);
    // Changer de conteneur : le nom quitte l'ancien.
    $api->attach('compose', $id, wanted($old['host'], ['serviceName' => $to]), $old);
    expect(urls_of(explode('/', $id)[1]))->toBe([$from => [], $to => ['https://neuf.test:3000/v1', "https://{$old['host']}:3000"]])
        ->and($api->composeServices($id))->toBe([$from, $to]);
    expect(fn () => $api->attach('compose', $id, wanted('x.test', ['serviceName' => 'absent']), null))->toThrow(ApiException::class, 'introuvable');
})->with([['services/svc1', 'front', 'back'], ['applications/cmp1', 'web-app', 'worker']]);

it('refuse d’écrire une liste Compose qu’il ne lit pas en entier', function (array $app, string $message) {
    $c = coolify()->connection;
    Http::fake(fn ($r) => Http::response(['uuid' => 'x', 'name' => 'x', 'build_pack' => 'dockercompose'] + $app));
    $c->base_url = 'https://coolify.example.com';
    $api = new Coolify($c);
    expect(fn () => $api->attach('compose', 'applications/x', wanted('n.test', ['serviceName' => 'web']), null))->toThrow(ApiException::class, $message);
    Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
})->with([
    'masqué' => [[], 'read:sensitive'],
    'une seule ligne' => [['docker_compose_raw' => 'services: {web: {image: x}}'], 'read:sensitive'],
    'service disparu' => [['docker_compose_raw' => "services:\n  web:\n    image: x\n", 'docker_compose_domains' => '{"ancien":{"domain":"https://a.test"}}'], 'n’est plus dans le fichier Compose'],
]);

it('retrouve un service Compose que Coolify a renommé', function () {
    $c = coolify()->connection;
    Http::fake(fn ($r) => Http::response(['uuid' => 'x', 'name' => 'x', 'build_pack' => 'dockercompose', 'docker_compose_raw' => "version: '3'\nservices: # pile\n  # commentaire\n  \"mon-api\":\n    image: x\n\n  web:\n    image: y\nvolumes:\n  data:\n", 'docker_compose_domains' => '{"mon_api":{"domain":"https://a.test,pas une adresse"}}']));
    $c->base_url = 'https://coolify.example.com';
    $api = new Coolify($c);
    expect($api->composeServices('applications/x'))->toBe(['mon-api', 'web'])->and($api->domains('compose', 'applications/x'))->toHaveCount(1)->{0}->serviceName->toBe('mon-api');
    // Réponse 200 sans effet : l'écriture n'est pas annoncée comme réussie, et l'adresse illisible est renvoyée telle quelle.
    expect(fn () => $api->attach('compose', 'applications/x', wanted('n.test', ['serviceName' => 'web']), null))->toThrow(ApiException::class, 'sans enregistrer');
    Http::assertSent(fn ($r) => $r->method() === 'PATCH' && $r['docker_compose_domains'] === [['name' => 'mon-api', 'domain' => 'https://a.test,pas une adresse'], ['name' => 'web', 'domain' => 'https://n.test:3000']]);
});

it('arrête l’étape quand Coolify n’enregistre rien', function (array $app, array $server, string $message) {
    coolify($app, $server);
    managed($this->ws, 'neuf.test');
    expect(step(reconfigure(Domain::firstWhere('fqdn', 'neuf.test'), ['hosts' => [route_to()]]), 'host:@'))->status->toBe('failed')->message->toContain($message)
        ->and(Domain::firstWhere('fqdn', 'neuf.test')->hosts()->count())->toBe(0);
})->with([
    'proxy arrêté' => [[], ['proxy' => false], 'état du proxy'],
    'étiquettes à la main' => [['labels' => false], [], 'à la main'],
]);

it('explique un nom déjà pris dans Coolify', function () {
    $api = coolify();
    expect(fn () => $api->attach('application', 'applications/app2', wanted('autre.test'), null))->toThrow(ApiException::class, 'autre.test est déjà utilisé par « site »');
});

it('dit qu’une application n’existe plus', function () {
    $api = coolify();
    expect(fn () => $api->domains('application', 'applications/partie'))->toThrow(ApiException::class)
        ->and(fn () => $api->redeploy('application', 'applications/partie'))->toThrow(ApiException::class)
        ->and(fn () => $api->domains('application', 'bases/x'))->toThrow(ApiException::class);
});

it('rend les erreurs de validation de Coolify', function () {
    $api = coolify();
    $api->connection->base_url = 'https://coolify.example.com';
    Http::fake(['*' => Http::response(['message' => 'Validation failed.', 'errors' => ['domains' => ['URL invalide.']]], 422)]);
    expect(fn () => $api->domains('application', 'applications/app1'))->toThrow(ApiException::class, 'URL invalide.');
});

it('bloque le plan sur ce que Coolify ne sait pas faire', function (array $route, string $message) {
    coolify();
    managed($this->ws, 'neuf.test');
    $issues = as_user($this->user)->postJson('/domaines/plan', config_for('neuf.test', ['hosts' => [route_to($route)]]))->json('issues');
    expect(collect($issues)->where('level', 'error')->pluck('message')->implode(' '))->toContain($message);
})->with([
    'certificat' => [['certificate' => 'custom'], 'Coolify choisit le certificat'],
    'application inconnue' => [['service_id' => 'applications/absente'], 'Choisis une application Coolify'],
]);

it('refuse un nom générique', function () {
    expect(coolify()->refusal(['name' => '*', 'certificate' => 'letsencrypt']))->toContain('générique');
});

it('bloque un nom déjà servi sur le même Coolify, pas ailleurs', function () {
    coolify();
    managed($this->ws, 'autre.test');
    $plan = fn (array $r) => collect(as_user($this->user)->postJson('/domaines/plan', config_for('autre.test', ['hosts' => [$r]]))->json('issues'));
    expect($plan(route_to(['service_id' => 'applications/app2']))->where('level', 'error')->pluck('message')->implode(' '))->toContain('refuse deux applications');
    dokploy_server();
    $dokploy = connect($this->ws, 'dokploy');
    $issues = $plan(['target' => 'dokploy', 'connection_id' => $dokploy->id, 'service_id' => 'app1'] + route_to());
    expect($issues->where('level', 'error'))->toBeEmpty()->and($issues->pluck('message')->implode(' '))->toContain('déjà servi par « site »');
});

it('exige que la connexion soit celle de la plateforme choisie', function () {
    coolify();
    managed($this->ws, 'neuf.test');
    as_user($this->user)->postJson('/domaines/plan', config_for('neuf.test', ['hosts' => [route_to(['target' => 'dokploy'])]]))->assertJsonPath('blocked', true);
    expect(fn () => Connectors::platform($this->ws->connection('cloudflare')))->toThrow(ApiException::class, 'n’héberge pas');
});

it('demande ton accord avant de remplacer une route au port inconnu', function () {
    coolify(['urls' => ['' => ['https://pris.test:5000', 'https://autre.test:3000']]]);
    managed($this->ws, 'pris.test');
    $op = reconfigure(Domain::firstWhere('fqdn', 'pris.test'), ['hosts' => [route_to()]]);
    $step = step($op, 'host:@');
    expect($step)->status->toBe('action_required')->message->toContain('port non communiqué par l’API')
        ->and(urls_of('app1')[''][0])->toBe('https://pris.test:5000');
    as_user($this->user)->post("/operations/{$op->id}/etapes/{$step->id}/approuver", ['hash' => $step->output['diff_hash']])->assertSessionHasNoErrors();
    expect(step($op, 'host:@')->status)->toBe('succeeded')->and(urls_of('app1')[''])->toBe(['https://pris.test:3000', 'https://autre.test:3000']);
});

it('reprend une réponse perdue sans doublon ni nouvel accord', function (string $how) {
    coolify();
    managed($this->ws, 'neuf.test');
    Simulator::fail('#^PATCH .*/applications/app1$#', $how);
    $op = reconfigure(Domain::firstWhere('fqdn', 'neuf.test'), ['hosts' => [route_to()]]);
    expect(step($op, 'host:@')->status)->toBe('waiting');
    advance($op);
    expect(step($op, 'host:@')->status)->toBe('succeeded')
        ->and(urls_of('app1')[''])->toBe(['https://autre.test:3000', 'https://www.autre.test:3000/api', 'https://neuf.test:3000']);
})->with(['lost', 'timeout']);

it('attend quand Coolify limite les appels ou qu’une autre écriture est en cours', function () {
    $api = coolify();
    managed($this->ws, 'neuf.test');
    Simulator::fail('#^PATCH .*/applications/app1$#', 429);
    expect(step(reconfigure(Domain::firstWhere('fqdn', 'neuf.test'), ['hosts' => [route_to()]]), 'host:@')->status)->toBe('waiting');
    Sleep::fake(syncWithCarbon: true);
    Cache::lock("coolify:{$api->connection->id}:applications/app2", 60)->get();
    try {
        $api->attach('application', 'applications/app2', wanted('n.test'), null);
    } catch (ApiException $e) {
        expect($e->transient())->toBeTrue()->and($e->getMessage())->toContain('en cours d’écriture');
    }
    expect(urls_of('app2'))->toBe(['' => []]);
});

it('n’écrase pas une route changée entre la lecture et l’écriture', function () {
    $api = coolify();
    [$old] = $api->domains('application', 'applications/app1');
    Simulator::set(['coolify/coolify/resources/app1/urls' => ['' => ['http://autre.test:3000']]]);
    expect(fn () => $api->attach('application', 'applications/app1', wanted('autre.test'), $old))->toThrow(ApiException::class, 'vient de changer')
        ->and(urls_of('app1'))->toBe(['' => ['http://autre.test:3000']]);
});

it('retire une seule route et conserve les autres', function () {
    coolify();
    $d = managed($this->ws, 'neuf.test');
    reconfigure(Domain::firstWhere('fqdn', 'neuf.test'), ['hosts' => [route_to()]]);
    $h = $d->hosts()->sole();
    as_user($this->user)->post("/domaines/{$d->id}/hotes/{$h->id}/detacher", ['remote' => true])->assertRedirect();
    $op = Operation::latest('id')->first();
    expect($op)->status->toBe('succeeded')->and($op->steps()->sole()->message)->toContain('prochain déploiement')
        ->and(urls_of('app1')[''])->toBe(['https://autre.test:3000', 'https://www.autre.test:3000/api'])
        ->and($d->hosts()->count())->toBe(0);
});

// --- déploiements et variables

/** Hôte déjà relié à une ressource Coolify. */
function hosted_on(string $service, string $type = 'application'): Domain
{
    $d = test()->ws->domains()->create(['fqdn' => 'site.test', 'unicode' => 'site.test']);
    $d->hosts()->create(['name' => '@', 'target' => 'coolify', 'connection_id' => test()->ws->connection('coolify')->id, 'service_type' => $type, 'service_id' => $service, 'service_label' => 'site', 'path' => '/']);

    return $d;
}

it('redéploie et suit le résultat', function () {
    coolify();
    $d = hosted_on('applications/app1');
    as_user($this->user)->post("/domaines/{$d->id}/hotes/{$d->hosts()->sole()->id}/redeployer")->assertRedirect();
    $op = Operation::latest('id')->first();
    expect(step($op, 'redeploy')->status)->toBe('waiting');
    advance($op);
    expect(step($op, 'redeploy'))->status->toBe('succeeded')->and(Simulator::log('#POST .*/deploy$#'))->toHaveCount(1);
});

it('ne confond pas un refus en 200 avec un déploiement', function () {
    coolify(server: ['deploy' => false]);
    $d = hosted_on('applications/app1');
    as_user($this->user)->post("/domaines/{$d->id}/hotes/{$d->hosts()->sole()->id}/redeployer");
    expect(step(Operation::latest('id')->first(), 'redeploy'))->status->toBe('failed')->message->toContain('refusé')->submitted_at->toBeNull();
});

it('dit qu’un service Compose n’est pas suivi et ne relance pas une demande incertaine', function () {
    $api = coolify();
    $d = hosted_on('services/svc1', 'compose');
    $url = "/domaines/{$d->id}/hotes/{$d->hosts()->sole()->id}/redeployer";
    as_user($this->user)->post($url);
    expect(step(Operation::latest('id')->first(), 'redeploy'))->status->toBe('succeeded')->message->toContain('ne suit pas');
    Simulator::fail('#POST .*/deploy$#', 'lost');
    as_user($this->user)->post($url);
    $op = Operation::latest('id')->first();
    advance($op);
    expect(step($op, 'redeploy'))->status->toBe('action_required')->message->toContain('n’a pas confirmé')->and(Simulator::log('#POST .*/deploy$#'))->toHaveCount(2)
        ->and($api->deployments('compose', 'services/svc1'))->toBeNull();
});

it('montre les déploiements de production', function () {
    $d = fn (string $id, string $status, int $pr = 0) => ['deployment_uuid' => $id, 'status' => $status, 'created_at' => '2026-12-01T10:00:00Z', 'commit_message' => null, 'pull_request_id' => $pr];
    coolify(['deployments' => [$d('a', 'finished'), $d('b', 'in_progress'), $d('c', 'cancelled-by-user'), $d('d', 'finished', 12)]]);
    $c = $this->ws->connection('coolify');
    $get = fn (string $type, string $id) => as_user($this->user)->getJson("/serveurs/{$c->id}/deploiements?".http_build_query(['type' => $type, 'id' => $id]))->assertOk();
    expect($get('application', 'applications/app1')->assertJsonPath('tracked', true)->json('deployments.*.status'))->toBe(['done', 'running', 'error']);
    $get('compose', 'services/svc1')->assertJson(['tracked' => false, 'deployments' => [], 'compose' => ['front', 'back']]);
});

it('n’écrit que les variables choisies, avec leurs réglages', function () {
    $env = fn (string $k, ?string $v, array $o = []) => $o + ['key' => $k, 'value' => $v, 'is_preview' => false, 'is_literal' => false, 'is_multiline' => false, 'is_shown_once' => false];
    coolify(['envs' => ['APP_URL' => $env('APP_URL', 'http://ancien', ['is_literal' => true]), 'CLE' => $env('CLE', "deux\nlignes", ['is_multiline' => true]), 'COFFRE' => $env('COFFRE', 'invisible', ['is_shown_once' => true]), 'APERCU' => $env('APERCU', 'x', ['is_preview' => true])]]);
    $d = hosted_on('applications/app1');
    $h = $d->hosts()->sole();
    $diff = as_user($this->user)->postJson("/domaines/{$d->id}/hotes/{$h->id}/environnement", ['keys' => ['APP_URL']])->assertOk()->json();
    expect($diff['rows'][0])->before->toBe('http://ancien')->after->toBe('https://site.test');
    as_user($this->user)->post("/domaines/{$d->id}/hotes/{$h->id}/environnement/appliquer", ['keys' => ['APP_URL'], 'fingerprint' => $diff['fingerprint']])->assertSessionHasNoErrors()->assertRedirect();
    $op = Operation::latest('id')->first();
    $envs = Simulator::state()['coolify']['coolify']['resources']['app1']['envs'];
    expect($op->steps()->sole()->status)->toBe('succeeded')->and($envs['APP_URL'])->toMatchArray(['value' => 'https://site.test', 'is_literal' => true])
        ->and($envs['CLE']['value'])->toBe("deux\nlignes")->and($envs['COFFRE']['value'])->toBe('invisible')
        ->and(json_encode($op->steps()->sole()->toArray()))->not->toContain('https://site.test')->not->toContain('deux');
    $lines = Connectors::platform($h->connection)->service('application', 'applications/app1')['env'];
    expect($lines)->toContain('CLE=deux\nlignes')->toContain('COFFRE=(verrouillée')->not->toContain('APERCU')->not->toContain('invisible');
});

it('refuse de comparer des valeurs masquées', function () {
    $api = coolify(['envs' => ['A' => ['key' => 'A', 'value' => 'secret', 'is_preview' => false]]], ['sensitive' => false]);
    expect(fn () => $api->service('application', 'applications/app1'))->toThrow(ApiException::class, 'read:sensitive');
});

it('envoie une valeur sans les guillemets d’un fichier .env', function () {
    $d = $this->ws->domains()->create(['fqdn' => 'mail.test', 'unicode' => 'mail.test']);
    $d->mailDomains()->create(['fqdn' => 'mail.test', 'status' => 'verified', 'key_secret' => 're_x', 'from_address' => 'a@mail.test', 'from_name' => 'L’atelier "Nord"']);
    expect(EnvFile::resolve($d, ['MAIL_FROM_NAME']))->toBe(['MAIL_FROM_NAME' => '"L’atelier \"Nord\""'])
        ->and(EnvFile::resolve($d, ['MAIL_FROM_NAME'], true))->toBe(['MAIL_FROM_NAME' => 'L’atelier "Nord"']);
});

// --- webhook

it('actualise l’aperçu après un déploiement Coolify réussi', function () {
    coolify();
    $h = hosted_on('applications/app1')->hosts()->sole();
    $h->update(['preview_enabled' => true]);
    $c = $h->connection;
    $this->postJson("/api/webhooks/dokploy/{$c->id}/hook-secret", ['event' => 'deployment_success'])->assertNotFound();
    $this->postJson("/api/webhooks/cloudflare/{$c->id}/hook-secret", [])->assertNotFound();
    foreach ([['event' => 'deployment_failed'], ['event' => 'deployment_success', 'pull_request_id' => 4], ['event' => 'deployment_success', 'application_name' => 'ailleurs']] as $body) {
        $this->postJson("/api/webhooks/coolify/{$c->id}/hook-secret", $body + ['application_name' => 'site'])->assertOk();
        expect($h->refresh()->next_preview_at)->toBeNull();
    }
    $this->postJson("/api/webhooks/coolify/{$c->id}/hook-secret", ['event' => 'deployment_success', 'application_name' => 'site'])->assertOk();
    expect($h->refresh()->next_preview_at)->not->toBeNull();
});
