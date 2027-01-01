<?php

use App\Application\Monitoring\Checker;
use App\Application\Monitoring\Uptime;
use App\Infrastructure\Demo\Simulator;
use App\Infrastructure\Net\BlockedDestination;
use App\Infrastructure\Net\SafeHttp;
use App\Jobs\CapturePreview;
use App\Jobs\FetchSearchStats;
use App\Models\Check;
use App\Models\Incident;
use App\Models\Notification;
use App\Models\Preview;
use App\Models\Probe;
use App\Models\SearchStat;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
    $this->domain = managed($this->ws, 'veille.test');
    $this->domain->update(['services' => ['cloudflare' => true, 'alerts' => true]]);
    $this->host = $this->domain->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1', 'monitor_enabled' => true, 'preview_enabled' => true, 'next_check_at' => now()]);
    $this->ws->channels()->create(['type' => 'webhook', 'label' => 'Crochet', 'config' => ['url' => 'https://crochet.test/x', 'secret' => 's']]);
    Simulator::set(['hooks/crochet.test' => []]);
});

function probe_host(): Check
{
    return app(Checker::class)->host(test()->host->fresh());
}

it('ouvre un incident après deux échecs, alerte une fois, puis au rétablissement', function () {
    Simulator::set(['sites/veille.test' => ['status' => 503]]);
    probe_host();
    expect(Incident::count())->toBe(0);
    foreach (range(1, 4) as $_) {
        probe_host();
    }
    expect(Incident::sole()->resolved_at)->toBeNull()->and(Simulator::state()['hooks']['crochet.test'])->toHaveCount(1);
    Simulator::set(['sites/veille.test' => ['status' => 200]]);
    probe_host();
    probe_host();
    expect(Incident::sole()->resolved_at)->not->toBeNull()->and(Simulator::state()['hooks']['crochet.test'])->toHaveCount(2);
});

it('suspend les alertes pendant une maintenance', function () {
    $this->domain->maintenanceWindows()->create(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
    Simulator::set(['sites/veille.test' => ['status' => 500]]);
    foreach (range(1, 3) as $_) {
        probe_host();
    }
    expect(Incident::count())->toBe(0)->and(Check::where('maintenance', true)->count())->toBe(3)
        ->and(Uptime::percent([$this->host->id]))->toBeEmpty();
});

it('ne confond pas un challenge Cloudflare ou une page protégée avec une panne', function () {
    Simulator::set(['sites/veille.test' => ['status' => 403, 'headers' => ['cf-mitigated' => 'challenge']]]);
    expect(probe_host()->status)->toBe('unknown');
    Simulator::set(['sites/veille.test' => ['status' => 401]]);
    expect(probe_host()->status)->toBe('up');
});

it('distingue une API sans page d’accueil d’un site disparu', function () {
    Simulator::set(['sites/veille.test' => ['status' => 404, 'body' => '{"detail":"Not Found"}']]);
    expect(probe_host()->status)->toBe('up');
    Simulator::set(['sites/veille.test' => ['status' => 404, 'body' => "404 page not found\n"]]);
    expect(probe_host()->error)->toContain('Traefik');
    Simulator::set(['sites/veille.test' => ['status' => 200]]);
    probe_host();
    Simulator::set(['sites/veille.test' => ['status' => 404, 'body' => 'Not Found']]);
    expect(probe_host()->status)->toBe('down');
});

it('alerte sur un certificat ou un domaine proche de l’expiration', function () {
    Simulator::set(['sites/veille.test' => ['status' => 200, 'certificate' => now()->addDays(5)->format('M j H:i:s Y').' GMT']]);
    probe_host();
    $this->domain->update(['expires_at' => now()->addDays(10), 'auto_renew' => false]);
    app(Checker::class)->domain($this->domain->fresh());
    app(Checker::class)->domain($this->domain->fresh());
    expect(Incident::pluck('kind')->sort()->values()->all())->toBe(['certificate', 'expiry']);
});

it('conserve les mesures pendant la durée prévue seulement', function () {
    Check::create(['host_id' => $this->host->id, 'status' => 'up', 'checked_at' => now()->subDays(120)]);
    probe_host();
    $this->artisan('data:prune');
    expect(Check::count())->toBe(1);
});

it('planifie les contrôles dus et rien d’autre', function () {
    $this->artisan('monitor:dispatch');
    $this->artisan('monitor:dispatch');
    expect(Check::count())->toBe(1);
    $this->travel(6)->minutes();
    $this->artisan('monitor:dispatch');
    expect(Check::count())->toBe(2);
});

it('accepte les mesures d’une sonde externe avec son seul jeton', function () {
    Probe::create(['workspace_id' => $this->ws->id, 'name' => 'Pi', 'token_hash' => hash('sha256', 'jeton-sonde')]);
    $this->getJson('/api/sonde/cibles')->assertUnauthorized();
    $this->withToken('jeton-sonde')->getJson('/api/sonde/cibles')->assertOk()->assertJsonPath('targets.0.url', 'https://veille.test/');
    $this->withToken('jeton-sonde')->postJson('/api/sonde/mesures', ['checks' => [['id' => $this->host->id, 'status' => 'up', 'latency_ms' => 80], ['id' => 9999, 'status' => 'down']]])->assertJson(['accepted' => 1]);
    expect(Check::sole()->source)->toBe('sonde:Pi');
});

it('bloque les destinations internes, y compris après redirection', function (array $site) {
    Simulator::set(['sites/piege.test' => $site, 'sites/interne.test' => ['ips' => ['169.254.169.254']]]);
    expect(fn () => app(SafeHttp::class)->get('https://piege.test/'))->toThrow(BlockedDestination::class);
})->with([
    'réseau privé' => [['ips' => ['192.168.1.10']]], 'IPv6 locale' => [['ips' => ['1.1.1.1', '::1']]], 'redirection vers métadonnées' => [['status' => 302, 'headers' => ['Location' => 'http://169.254.169.254/latest/meta-data']]],
    'redirection par nom' => [['status' => 302, 'headers' => ['Location' => 'https://interne.test/']]], 'autre protocole' => [['status' => 302, 'headers' => ['Location' => 'file:///etc/passwd']]], 'autre port' => [['status' => 302, 'headers' => ['Location' => 'https://piege.test:6379/']]], 'boucle' => [['status' => 302, 'headers' => ['Location' => '/']]],
]);

it('garde cinq versions, la référence et la dernière image valide', function () {
    foreach (range(1, 4) as $_) {
        CapturePreview::dispatchSync($this->host->id, 'desktop');
    }
    $first = Preview::orderBy('id')->first();
    as_user($this->user)->post("/apercus/{$first->id}/reference");
    foreach (range(1, 4) as $_) {
        CapturePreview::dispatchSync($this->host->id, 'desktop');
    }
    $ok = Preview::where('status', 'success')->get();
    expect($ok)->toHaveCount(5)->and($ok->contains($first))->toBeTrue();
    Storage::assertExists($ok->pluck('file')->all());
    expect(collect(Storage::allFiles('previews'))->filter(fn ($f) => str_ends_with($f, '.tmp')))->toBeEmpty();

    Simulator::fail('#POST renderer.sim.test/capture#', 500);
    CapturePreview::dispatchSync($this->host->id, 'desktop');
    expect(Preview::where('status', 'success')->count())->toBe(5)->and(Preview::where('status', 'failed')->sole()->reason)->not->toBeEmpty();
});

it('signale un changement visuel confirmé par une deuxième capture', function () {
    CapturePreview::dispatchSync($this->host->id, 'desktop');
    Simulator::set(['diff' => 42.0]);
    $before = count(Simulator::log('#renderer.sim.test/capture#'));
    CapturePreview::dispatchSync($this->host->id, 'desktop');
    expect(count(Simulator::log('#renderer.sim.test/capture#')) - $before)->toBe(2)
        ->and($this->domain->auditLogs()->where('action', 'preview.changed')->value('summary'))->toContain('pas forcément une anomalie');
});

it('ne capture pas en affichant le tableau de bord', function () {
    CapturePreview::dispatchSync($this->host->id, 'desktop');
    $before = Simulator::log();
    as_user($this->user)->get('/')->assertOk();
    as_user($this->user)->get('/domaines')->assertOk();
    expect(Simulator::log())->toBe($before);
});

it('ne transmet au rendu que l’adresse, le format et les masques', function () {
    CapturePreview::dispatchSync($this->host->id, 'mobile');
    $seen = Simulator::state()['capture'];
    expect(array_keys($seen))->toBe(['url', 'format', 'masks'])->and($seen['url'])->toBe('https://veille.test/');
});

it('relance une capture après un déploiement signalé', function () {
    dokploy_server();
    $c = connect($this->ws, 'dokploy');
    $this->host->update(['connection_id' => $c->id, 'service_label' => 'site', 'next_preview_at' => now()->addDay()]);
    $this->postJson("/api/webhooks/dokploy/{$c->id}/mauvais", ['status' => 'success'])->assertNotFound();
    $this->postJson("/api/webhooks/dokploy/{$c->id}/hook-secret", ['status' => 'success', 'applicationName' => 'site'])->assertOk();
    expect($this->host->fresh()->next_preview_at->lt(now()->addMinute()))->toBeTrue();
});

it('garde les statistiques Google et signale une autorisation révoquée', function () {
    $g = connect($this->ws, 'google');
    $this->domain->setService('search_console', 'active', null, ['connection_id' => $g->id]);
    FetchSearchStats::dispatchSync($this->domain->id, 30);
    expect(SearchStat::sole()->data)->toHaveKeys(['current', 'previous', 'queries', 'pages', 'series']);
    Simulator::fail('#google.sim.test#', 401);
    FetchSearchStats::dispatchSync($this->domain->id, 30);
    expect($g->refresh()->status)->toBe('error')->and(SearchStat::count())->toBe(1)->and($this->domain->fresh()->service('search_console')->state)->toBe('error');
});

it('affiche toutes les pages avec des données réelles', function (string $url) {
    probe_host();
    CapturePreview::dispatchSync($this->host->id, 'desktop');
    as_user($this->user)->get(str_replace('{id}', (string) $this->domain->id, $url))->assertOk();
})->with(['/', '/domaines?statut=active&q=ve', '/domaines/nouveau', '/domaines/{id}', '/domaines/{id}?onglet=routes', '/domaines/{id}?onglet=messagerie', '/domaines/{id}?onglet=protection', '/domaines/{id}?onglet=seo', '/domaines/{id}?onglet=monitoring', '/domaines/{id}?onglet=zone', '/domaines/{id}?onglet=apercu', '/domaines/{id}/configurer', '/zones-dns', '/serveurs', '/messagerie', '/securite', '/search-console', '/monitoring', '/journal', '/connexions', '/parametres/espace', '/parametres/profil', '/parametres/securite', '/parametres/apparence']);

it('alerte quand un domaine en renouvellement automatique a tout de même expiré', function () {
    $this->domain->update(['auto_renew' => false, 'expires_at' => now()->addDays(5)]);
    app(Checker::class)->domain($this->domain);
    $this->domain->update(['auto_renew' => true, 'expires_at' => now()->subDays(3)]);
    app(Checker::class)->domain($this->domain->fresh());
    expect(Incident::sole()->resolved_at)->toBeNull()->and(Incident::sole()->message)->toContain('a expiré');
    $this->domain->update(['expires_at' => now()->addYear()]);
    app(Checker::class)->domain($this->domain->fresh());
    expect(Incident::sole()->resolved_at)->not->toBeNull()->and(Notification::latest('id')->value('body'))->toContain('est renouvelé');
});

it('ferme les incidents d’un hôte dont la surveillance est coupée', function (string $how) {
    Simulator::set(['sites/veille.test' => ['status' => 503]]);
    probe_host();
    probe_host();
    expect(Incident::whereNull('resolved_at')->count())->toBe(1);
    $how === 'fiche'
        ? as_user($this->user)->patch("/domaines/{$this->domain->id}/hotes/{$this->host->id}", ['monitor_enabled' => false])->assertSessionHasNoErrors()
        : as_user($this->user)->put("/domaines/{$this->domain->id}/configurer", ($c = config_for('veille.test', ['services' => ['cloudflare' => true]])) + ['plan_hash' => as_user($this->user)->postJson("/domaines/{$this->domain->id}/plan", $c)->json('hash')])->assertSessionHasNoErrors();
    expect(Incident::whereNull('resolved_at')->count())->toBe(0);
})->with(['fiche', 'assistant']);

it('tient un incident par source quand la sonde externe et le serveur se contredisent', function () {
    $c = app(Checker::class);
    $host = $this->host->fresh();
    foreach (range(1, 6) as $_) {
        $c->record($host, ['status' => 'down', 'error' => 'x']);
        $c->record($host, ['status' => 'up'], 'sonde:Pi');
    }
    expect(Incident::sole()->resolved_at)->toBeNull()->and(Notification::count())->toBe(1);
});
