<?php

use App\Application\Discovery;
use App\Application\Monitoring\Checker;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Demo\Simulator;
use App\Jobs\SyncConnection;
use App\Models\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
});

it('ne ranime pas une connexion retirée pendant sa lecture', function (int $status) {
    $c = connect($this->ws, 'dokploy');
    $c->update(['base_url' => 'https://vrai.exemple.fr', 'status' => 'error']);
    Http::fake(['vrai.exemple.fr/*' => function () use ($c, $status) {
        Connection::whereKey($c->id)->update(['status' => 'disconnected', 'inventory' => null]);

        return Http::response('[]', $status);
    }]);
    (new SyncConnection($c->id))->handle();
    expect($c->refresh()->status)->toBe('disconnected')->and($c->inventory)->toBeNull();
})->with([200, 500]);

it('ne repropose pas une route qui vient d’être retirée', function () {
    dokploy_server();
    $d = managed($this->ws, 'retire.test');
    $c = connect($this->ws, 'dokploy');
    $api = Connectors::platform($c);
    $api->attach('application', 'app1', ['host' => 'app.retire.test', 'path' => '/', 'port' => 80, 'https' => true, 'certificateType' => 'none', 'serviceName' => null], null);
    (new SyncConnection($c->id))->handle();
    $found = fn () => collect(app(Discovery::class)->untracked($d->refresh()))->firstWhere('name', 'app');
    expect($found()['source'])->toBe('route');
    app(Discovery::class)->track($d, ['app']);
    $host = $d->hosts()->where('name', 'app')->firstOrFail();
    as_user($this->user)->post("/domaines/{$d->id}/hotes/{$host->id}/detacher", ['remote' => true])->assertRedirect();
    expect($found())->toBeNull()->and(Simulator::state()['dokploy']['dokploy']['domains'])->toBe([]);
});

it('garde une panne 404 ouverte après la purge des anciens contrôles', function () {
    $d = managed($this->ws, 'perdu.test');
    $h = $d->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1', 'monitor_enabled' => true]);
    Simulator::set(['sites/perdu.test' => ['status' => 200]]);
    app(Checker::class)->host($h);
    Simulator::set(['sites/perdu.test' => ['status' => 404]]);
    foreach (range(1, (int) config('domainpilot.monitoring.failures_before_incident')) as $ignored) {
        app(Checker::class)->host($h);
    }
    expect($h->incidents()->whereNull('resolved_at')->count())->toBe(1);
    $h->checks()->where('http_status', 200)->delete();
    expect(app(Checker::class)->host($h)->status)->toBe('down')->and($h->incidents()->whereNull('resolved_at')->count())->toBe(1);
});

it('prévient avant qu’un changement DNS éloigne un site de son serveur', function () {
    $d = managed($this->ws, 'quitte.test');
    $zone = $d->zone()->firstOrCreate([], ['status' => 'local']);
    $zone->update(['connection_id' => null, 'remote_id' => null, 'status' => 'local']);
    $zone->records()->delete();
    $zone->records()->create(['type' => 'A', 'name' => '@', 'content' => '1.1.1.1', 'ttl' => 300]);
    $d->hosts()->create(['name' => '@', 'target' => 'dokploy', 'connection_id' => connect($this->ws, 'dokploy')->id, 'service_type' => 'application', 'service_id' => 'app1', 'address' => '1.1.1.1']);
    $change = fn (array $r) => as_user($this->user)->postJson("/domaines/{$d->id}/zone/previsualiser", ['upsert' => [['type' => 'A', 'name' => '@', 'content' => '1.1.1.1', 'ttl' => 300, ...$r]], 'delete' => []])->assertOk();
    $away = $change(['content' => '203.0.113.77', 'replaces' => ['type' => 'A', 'name' => '@', 'content' => '1.1.1.1', 'ttl' => 300]]);
    expect(array_column($away->json('issues'), 'code'))->toContain('route_mismatch')->and($away->json('blocked'))->toBeFalse();
    expect(array_column($change(['name' => 'autre'])->json('issues'), 'code'))->not->toContain('route_mismatch');
});

it('lit les aperçus de tous les sites en une requête', function () {
    $d = managed($this->ws, 'apercus.test');
    foreach (['@', 'a', 'b'] as $name) {
        $h = $d->hosts()->create(['name' => $name, 'target' => 'external', 'address' => '1.1.1.1', 'preview_enabled' => true]);
        $h->previews()->create(['status' => 'failed', 'format' => 'desktop', 'reason' => "échec {$name}", 'captured_at' => now()]);
    }
    DB::enableQueryLog();
    as_user($this->user)->get("/domaines/{$d->id}?onglet=apercu")->assertInertia(fn ($p) => $p->where('previews.1.failure.reason', 'échec a')->where('previews.2.versions', []));
    // Une pour l'image d'en-tête de la fiche, une pour l'onglet : jamais une par site.
    expect(collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "previews"')))->toHaveCount(2);
});
