<?php

use App\Application\Update;
use App\Infrastructure\Demo\Simulator;
use App\Jobs\UpdateApplication;
use App\Models\AuditLog;
use App\Models\Notification;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** DomainPilot hébergé par le Dokploy de démonstration. @param array<string, mixed> $service */
function hosted(array $service = []): void
{
    config(['app.url' => 'https://pilote.exemple.test']);
    Cache::forget('domainpilot:update:check');
    Cache::forget('domainpilot:update:state');
    Simulator::set(['dokploy/dokploy' => ['ip' => '1.1.1.1', 'domains' => ['d1' => ['domainId' => 'd1', 'host' => 'Pilote.exemple.test', 'composeId' => 'self']], 'deployments' => ['self' => [['deploymentId' => 'ancien', 'status' => 'done', 'createdAt' => now()->subDay()->toIso8601String()]]], 'services' => [
        'self' => $service + ['type' => 'compose', 'name' => 'app', 'project' => 'Outils', 'environment' => 'production', 'status' => 'done', 'env' => '', 'compose' => ['web'],
            'sourceType' => 'github', 'owner' => 'moi', 'repository' => 'DomainPilot', 'branch' => 'main', 'composePath' => './app/compose.production.yaml',
            'backups' => [['backupId' => 'b1', 'databaseType' => 'postgres', 'database' => config('database.connections.pgsql.database')]]],
    ]]]);
    test()->user->workspace()->connections()->delete();
    test()->server = connect(test()->user->workspace(), 'dokploy');
}

function published(string $version = '99.0.0', int $status = 200): void
{
    Http::fake(['api.github.com/*' => Http::response($status === 200 ? json_encode(['version' => $version]) : '{}', $status)]);
}

/** Écritures reçues par Dokploy, simulé ou non, dans l'ordre. @return list<string> */
function dokploy_writes(): array
{
    $real = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn ($r) => $r->method() === 'POST')->map(fn ($r) => basename($r->url()))->values()->all();

    return [...array_map('basename', Simulator::log('#^POST .*(backup|deploy)#')), ...$real];
}

beforeEach(function () {
    $this->user = owner();
});

it('annonce la version publiée sur la branche déployée', function () {
    hosted();
    published();
    config(['domainpilot.update_token' => 'jeton-lecture']);
    as_user($this->user)->post('/parametres/mise-a-jour/verifier')->assertRedirect();
    Http::assertSent(fn ($r) => $r->url() === 'https://api.github.com/repos/moi/DomainPilot/contents/app/package.json?ref=main' && $r->hasHeader('Authorization', 'Bearer jeton-lecture'));
    as_user($this->user)->get('/parametres/mise-a-jour')->assertInertia(fn ($p) => $p->component('settings/Update')->where('available', '99.0.0')->where('update', ['version' => '99.0.0', 'ready' => true])->where('check.server', 'Dokploy')->where('check.backup', true)->where('state', null));
    expect(json_encode(Update::lastCheck()))->not->toContain('jeton-lecture');
});

it('ne propose rien quand la version est à jour', function () {
    hosted();
    published(Update::current());
    $this->artisan('update:check')->assertSuccessful();
    expect(Update::lastCheck()['latest'])->toBe(Update::current())->and(Update::available())->toBeNull();
    as_user($this->user)->post('/parametres/mise-a-jour', ['version' => Update::current()])->assertStatus(422);
});

it('explique pourquoi la version est illisible', function (int $status, string $token, string $text) {
    hosted();
    published(status: $status);
    config(['domainpilot.update_token' => $token]);
    expect(Update::check($this->user->workspace())['error'])->toContain($text);
})->with([[404, '', 'DOMAINPILOT_UPDATE_TOKEN'], [404, 'x', 'ne donne pas accès'], [401, 'x', 'expiré'], [403, 'x', 'limite'], [500, '', 'n’a pas pu']]);

it('refuse un numéro de version fantaisiste', function () {
    hosted();
    published('1.0.0; rm -rf');
    expect(Update::check($this->user->workspace()))->latest->toBeNull()->error->toContain('n’a pas pu');
});

it('signale GitHub muet, un autre dépôt, un serveur absent ou en panne', function () {
    config(['app.url' => 'https://ailleurs.test']);
    hosted();
    Http::fake(['api.github.com/*' => fn () => throw new ConnectionException('x')]);
    expect(Update::check($this->user->workspace())['error'])->toContain('GitHub ne répond pas');
    hosted(['sourceType' => 'git']);
    expect(Update::check($this->user->workspace())['error'])->toContain('dépôt GitHub');
    $this->server->update(['credentials' => ['token' => 'faux']]);
    expect(Update::check($this->user->workspace())['error'])->toContain('Dokploy');
});

it('sauvegarde, déploie une seule fois et suit la fin', function () {
    hosted();
    published();
    Update::check($this->user->workspace());
    as_user($this->user)->post('/parametres/mise-a-jour', ['version' => '99.0.0'])->assertRedirect()->assertSessionHasNoErrors();
    expect(dokploy_writes())->toBe(['backup.manualBackupCompose', 'compose.deploy'])
        ->and(AuditLog::where('action', 'app.update')->count())->toBe(1);
    as_user($this->user)->getJson('/parametres/mise-a-jour/etat')->assertJson(['status' => 'done', 'to' => '99.0.0'])->assertJsonMissingPath('compose_id');
});

it('réserve la mise à jour au propriétaire, identité confirmée', function () {
    hosted();
    Queue::fake();
    as_user($this->user, false)->post('/parametres/mise-a-jour', ['version' => null])->assertRedirect('/user/confirm-password');
    as_user(member($this->user->workspace()))->get('/parametres/mise-a-jour')->assertForbidden();
    as_user(member($this->user->workspace()))->post('/parametres/mise-a-jour', ['version' => null])->assertForbidden();
    Queue::assertNothingPushed();
});

it('refuse une version non vérifiée et une seconde mise à jour', function () {
    hosted();
    published();
    Queue::fake();
    as_user($this->user)->post('/parametres/mise-a-jour', ['version' => '99.0.0'])->assertStatus(422);
    Update::check($this->user->workspace());
    as_user($this->user)->post('/parametres/mise-a-jour', ['version' => '98.0.0'])->assertStatus(422);
    as_user($this->user)->post('/parametres/mise-a-jour', ['version' => '99.0.0'])->assertRedirect();
    as_user($this->user)->post('/parametres/mise-a-jour', ['version' => '99.0.0'])->assertStatus(409);
    Queue::assertPushed(UpdateApplication::class, 1);
    $this->server->update(['inventory' => []]);
    as_user($this->user)->post('/parametres/mise-a-jour', ['version' => '99.0.0'])->assertStatus(422);
});

it('installe la branche quand la version est illisible', function () {
    hosted();
    published(status: 404);
    Update::check($this->user->workspace());
    as_user($this->user)->post('/parametres/mise-a-jour', ['version' => null])->assertRedirect();
    expect(Update::state())->status->toBe('done')->to->toBe('branche main');
});

it('n’installe rien sans sauvegarde réussie', function () {
    hosted(['backups' => []]);
    published();
    expect(Update::check($this->user->workspace())['backup'])->toBeFalse();
    as_user($this->user)->post('/parametres/mise-a-jour', ['version' => '99.0.0'])->assertStatus(422);
    Update::begin('99.0.0', $this->server->id, 'self');
    (new UpdateApplication($this->server->id, 'self', '99.0.0'))->handle();
    expect(Update::state())->status->toBe('failed')->message->toContain('Aucune sauvegarde')->and(dokploy_writes())->toBe([]);
});

it('s’arrête si la sauvegarde échoue ou si la version a changé', function () {
    hosted();
    Http::fake(['api.github.com/*' => Http::response('{"version":"99.0.1"}')]);
    Update::begin('99.0.0', $this->server->id, 'self');
    (new UpdateApplication($this->server->id, 'self', '99.0.0'))->handle();
    expect(Update::state()['message'])->toContain('a changé')->and(dokploy_writes())->toBe([]);

    $this->server->update(['base_url' => 'https://vrai.exemple.fr']);
    Http::fake(['vrai.exemple.fr/api/compose.one*' => Http::response(['sourceType' => 'github', 'owner' => 'm', 'repository' => 'd', 'branch' => 'main', 'backups' => [['backupId' => 'b', 'databaseType' => 'postgres', 'database' => config('database.connections.pgsql.database')]]]),
        'vrai.exemple.fr/api/backup.manualBackupCompose' => Http::response(['message' => 'Error running manual Compose backup'], 400)]);
    Update::begin('99.0.1', $this->server->id, 'self');
    (new UpdateApplication($this->server->id, 'self', '99.0.1'))->handle();
    expect(Update::state()['message'])->toContain('Rien n’a été installé')->and(dokploy_writes())->toBe(['backup.manualBackupCompose']);
});

it('ne renvoie jamais un déploiement au résultat inconnu', function (int $status, string $expected) {
    hosted();
    $this->server->update(['base_url' => 'https://vrai.exemple.fr']);
    Http::fake(['api.github.com/*' => Http::response('{"version":"99.0.0"}'),
        'vrai.exemple.fr/api/compose.one*' => Http::response(['sourceType' => 'github', 'owner' => 'm', 'repository' => 'd', 'branch' => 'main', 'backups' => [['backupId' => 'b', 'databaseType' => 'postgres', 'database' => config('database.connections.pgsql.database')]]]),
        'vrai.exemple.fr/api/backup.manualBackupCompose' => Http::response('true'),
        'vrai.exemple.fr/api/deployment.allByCompose*' => Http::response([]),
        'vrai.exemple.fr/api/compose.deploy' => Http::response([], $status)]);
    Update::begin('99.0.0', $this->server->id, 'self');
    (new UpdateApplication($this->server->id, 'self', '99.0.0'))->handle();
    expect(Update::state()['status'])->toBe($expected)->and(array_count_values(dokploy_writes())['compose.deploy'])->toBe(1);
})->with([[502, 'deploying'], [403, 'failed']]);

it('rend compte d’un déploiement raté, muet ou interrompu', function () {
    hosted();
    Update::begin('99.0.0', $this->server->id, 'self');
    Update::put(['status' => 'deploying', 'previous' => 'ancien']);
    expect(Update::state()['status'])->toBe('deploying');
    $this->travel(31)->minutes();
    expect(Update::state()['message'])->toContain('n’annonce pas la fin');
    Update::put(['status' => 'deploying', 'previous' => 'autre']);
    Simulator::set(['dokploy/dokploy/deployments/self' => [['deploymentId' => 'n', 'status' => 'error', 'createdAt' => now()->toIso8601String()]]]);
    expect(Update::state()['message'])->toContain('a échoué');
    Update::begin('99.0.0', $this->server->id, 'self');
    $this->travel(16)->minutes();
    expect(Update::state()['message'])->toContain('interrompue avant');
    (new UpdateApplication($this->server->id, 'self', '99.0.0'))->failed(null);
    expect(Update::state()['message'])->toContain('Vérifie les déploiements');
});

it('annonce la release publiée hors de Dokploy, sans pouvoir l’installer d’ici', function () {
    Queue::fake();
    config(['app.url' => 'https://ailleurs.test']);
    Http::fake(['api.github.com/repos/n-ramos/DomainPilot/releases/latest' => Http::response(['tag_name' => 'v99.0.0'])]);
    $this->artisan('update:check')->assertSuccessful();
    as_user($this->user)->get('/parametres/mise-a-jour')->assertInertia(fn ($p) => $p->where('available', '99.0.0')->where('check.manual', true)->where('update.ready', false)->where('check.server', null)->where('check.error', null));
    as_user($this->user)->post('/parametres/mise-a-jour', ['version' => '99.0.0'])->assertStatus(422);
    Queue::assertNothingPushed();
});

it('dit que rien n’est publié hors de Dokploy', function () {
    config(['app.url' => 'https://ailleurs.test']);
    Http::fake(['api.github.com/*' => Http::response([], 404)]);
    expect(Update::check($this->user->workspace()))->latest->toBeNull()->manual->toBeTrue()->error->toContain('n’a rien publié');
});

it('n’installe plus rien après un abandon annoncé, ni deux fois après une relance', function () {
    hosted();
    published();
    $job = new UpdateApplication($this->server->id, 'self', '99.0.0');
    Update::begin('99.0.0', $this->server->id, 'self');
    $this->travel(16)->minutes();
    expect(Update::state()['status'])->toBe('failed');
    $job->handle();
    expect(dokploy_writes())->toBe([]);
    Update::begin('99.0.0', $this->server->id, 'self');
    $job->handle();
    $job->handle();
    expect(dokploy_writes())->toBe(['backup.manualBackupCompose', 'compose.deploy']);
    $job->failed(null);
    expect(Update::state()['status'])->toBe('done');
});

it('garde l’annonce quand GitHub est muet une fois', function () {
    hosted();
    Http::fake(['api.github.com/*' => Http::sequence()->push('{"version":"99.0.0"}')->push('{}', 500)->push('{}', 500)]);
    $ws = $this->user->workspace();
    Update::check($ws);
    expect(Update::check($ws)['error'])->not->toBeNull()->and(Update::available())->toBe('99.0.0');
    Update::check($ws);
    expect(Update::available())->toBeNull();
});

it('annonce une nouvelle version une seule fois, aux propriétaires', function () {
    hosted();
    $seen = Update::current();
    Http::fake(['api.github.com/*' => function () use (&$seen) {
        return Http::response(json_encode(['version' => $seen]));
    }]);
    $viewer = member($this->user->workspace(), null, 'viewer');
    $this->artisan('update:check');
    expect(Notification::where('kind', 'update')->count())->toBe(0);
    $seen = '99.0.0';
    $this->artisan('update:check');
    $this->artisan('update:check');
    $n = Notification::where('kind', 'update')->sole();
    expect($n->user_id)->toBe($this->user->id)->not->toBe($viewer->id)->and($n->title)->toBe('DomainPilot 99.0.0 est disponible')->and($n->body)->toContain(Update::current());
    as_user($this->user)->get(route('notifications.open', $n))->assertRedirect('/parametres/mise-a-jour');
});
