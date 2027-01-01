<?php

use App\Application\Dns\ZoneService;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Demo\Simulator;
use App\Jobs\SyncConnection;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\OperationStep;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->beforeEach(function () {
    // Aucun test ne peut joindre un vrai fournisseur : seuls les hôtes simulés répondent.
    Http::preventStrayRequests();
    Storage::fake();
    test()->withoutVite();
    config(['domainpilot.purchases_enabled' => true, 'domainpilot.resend.webhook_secret' => 'whsec_'.base64_encode('secret-de-test')]);
})->in('Feature');

/** Propriétaire avec second facteur et mot de passe confirmé récemment. */
function owner(): User
{
    $user = User::factory()->withTwoFactor()->create();
    Workspace::create(['name' => 'Espace'])->users()->attach($user, ['role' => 'owner']);

    return $user;
}

function member(Workspace $ws, ?int $projectId = null, string $role = 'viewer'): User
{
    $user = User::factory()->withTwoFactor()->create();
    $ws->users()->attach($user, ['role' => 'member']);
    if ($projectId) {
        $user->projects()->attach($projectId, ['role' => $role]);
    }

    return $user;
}

/** Session authentifiée. $confirmed : réauthentification récente. */
function as_user(User $user, bool $confirmed = true): TestCase
{
    /** @var TestCase $t */
    $t = test();

    return $t->actingAs($user)->withSession($confirmed ? ['auth.password_confirmed_at' => now()->getTimestamp()] : []);
}

function connect(Workspace $ws, string $provider, string $name = '', string $sim = ''): Connection
{
    $data = Simulator::connection($provider, $sim);
    $data['credentials'] += ['hook' => 'hook-secret'] + (Connectors::MAP[$provider]::OWNER ? ['owner' => ['given' => 'A', 'family' => 'B', 'email' => 'a@b.test', 'type' => 'individual']] : []);
    $c = $ws->connections()->create(['name' => $name ?: ucfirst($provider), 'status' => 'unknown'] + $data);
    (new SyncConnection($c->id))->handle();

    return $c->refresh();
}

function dokploy_server(string $name = 'dokploy', string $ip = '1.1.1.1'): void
{
    Simulator::set(["dokploy/{$name}" => ['ip' => $ip, 'domains' => [], 'deployments' => ['app1' => [], 'cmp1' => []], 'services' => [
        'app1' => ['type' => 'application', 'name' => 'site', 'project' => 'Client', 'environment' => 'production', 'status' => 'done', 'env' => "APP_NAME=Site\nSECRET_X=garder"],
        'cmp1' => ['type' => 'compose', 'name' => 'stack', 'project' => 'Client', 'environment' => 'production', 'status' => 'done', 'env' => '', 'compose' => ['web', 'worker']],
    ]]]);
}

/** Domaine suivi avec zone Cloudflare active. @param list<array<string, mixed>> $records */
function managed(Workspace $ws, string $fqdn, array $records = []): Domain
{
    $cf = $ws->connection('cloudflare') ?? connect($ws, 'cloudflare');
    $id = 'zone-'.$fqdn;
    $zone = Simulator::zone($id, $fqdn, 'active');
    foreach ($records as $i => $r) {
        $zone['records']["r{$i}"] = ['id' => "r{$i}", 'ttl' => 1, 'name' => $r['name'] === '@' ? $fqdn : $r['name'].'.'.$fqdn] + $r + ['proxied' => false];
    }
    Simulator::set(["zones/{$id}" => $zone]);
    $domain = $ws->domains()->create(['fqdn' => $fqdn, 'unicode' => $fqdn, 'dns_id' => $cf->id, 'services' => ['cloudflare' => true]]);
    $dns = $domain->zone()->create(['connection_id' => $cf->id, 'remote_id' => $id, 'status' => 'active', 'complete' => true]);
    app(ZoneService::class)->sync($dns);

    return $domain->refresh();
}

/** @param array<string, mixed> $o @return array<string, mixed> */
function config_for(string $fqdn, array $o = []): array
{
    return $o + ['fqdn' => $fqdn, 'mode' => 'connect', 'profile' => 'custom', 'environment' => 'production', 'hosts' => [], 'services' => [], 'mail' => []];
}

/** Demande le plan puis l'approuve, comme l'assistant. @param array<string, mixed> $config */
function launch(User $user, array $config): Operation
{
    $plan = as_user($user)->postJson('/domaines/plan', $config)->assertOk()->json();
    expect($plan['issues'])->not->toContain(['level' => 'error']);
    as_user($user)->post('/domaines', $config + ['plan_hash' => $plan['hash'], 'confirm_fqdn' => $config['fqdn'], 'confirm_renewal' => true])->assertSessionHasNoErrors()->assertRedirect();

    return Operation::latest('id')->firstOrFail();
}

/** Modifie un domaine suivi, comme l'assistant. @param array<string, mixed> $o */
function reconfigure(Domain $d, array $o): Operation
{
    $c = config_for($d->fqdn, $o);
    $plan = as_user(test()->user)->postJson("/domaines/{$d->id}/plan", $c)->assertOk()->json();
    as_user(test()->user)->put("/domaines/{$d->id}/configurer", $c + ['plan_hash' => $plan['hash']])->assertSessionHasNoErrors();

    return Operation::latest('id')->firstOrFail();
}

function step(Operation $op, string $key): OperationStep
{
    return $op->refresh()->steps()->where('key', $key)->firstOrFail();
}

/** Fait avancer les étapes en attente, comme la commande planifiée. */
function advance(Operation $op, int $times = 1): Operation
{
    for ($i = 0; $i < $times; $i++) {
        test()->travel(2)->hours();
        test()->artisan('operations:resume');
    }

    return $op->refresh();
}
