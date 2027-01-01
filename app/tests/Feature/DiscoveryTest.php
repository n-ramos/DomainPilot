<?php

use App\Application\Discovery;
use App\Infrastructure\Demo\Simulator;
use App\Jobs\CheckDomain;
use App\Jobs\SyncConnection;
use App\Models\Domain;

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
    dokploy_server();
    foreach (['a.test' => 'ns1.gandi.net', 'ailleurs.test' => 'ns1.autre.test', 'refuse.test' => 'ns1.gandi.net'] as $f => $ns) {
        Simulator::set(["registrar/{$f}" => ['expires' => now()->addYear()->toIso8601String(), 'autorenew' => true, 'ns' => [$ns], 'ds' => [], 'at' => 'gandi'], "livedns/{$f}" => []]);
    }
    $this->routes = function (array $hosts): void {
        Simulator::set(['dokploy/dokploy/domains' => collect($hosts)->mapWithKeys(fn ($h, $i) => ["d{$i}" => ['domainId' => "d{$i}", 'applicationId' => 'app1', 'host' => explode('/', $h)[0], 'path' => '/'.(explode('/', $h)[1] ?? ''), 'port' => 3000, 'https' => true, 'certificateType' => 'letsencrypt']])->all()]);
    };
    ($this->routes)(['a.test/api', 'a.test', 'app.a.test', 'x.orphelin.test', 'demo-1-1-1-1.sslip.io']);
    $this->gandi = connect($this->ws, 'gandi');
    $this->dokploy = connect($this->ws, 'dokploy');
    $this->sync = fn ($c) => (new SyncConnection($c->id))->handle();
    $this->auto = fn () => $this->ws->refresh()->update(['settings' => ['auto_sync' => true] + ($this->ws->settings ?? [])]);
});

it('propose les domaines des registrars et ceux déduits de Dokploy', function () {
    $found = collect(app(Discovery::class)->candidates($this->ws))->keyBy('fqdn');
    expect($found->keys()->all())->toBe(['a.test', 'ailleurs.test', 'orphelin.test', 'refuse.test'])
        ->and($found['a.test']['routes'])->toBe(3)->and($found['orphelin.test']['sources'])->toBe(['Dokploy']);
});

it('active les captures des sites reliés, sauf si elles ont été refusées', function () {
    ($this->routes)(['a.test', 'www.a.test', 'app.a.test', 'x.orphelin.test']);
    ($this->auto)();
    $refused = $this->ws->domains()->create(['fqdn' => 'orphelin.test', 'unicode' => 'orphelin.test', 'services' => ['preview' => false]]);
    ($this->sync)($this->dokploy);
    $a = Domain::where('fqdn', 'a.test')->sole();
    expect($a->hosts->where('preview_enabled', true)->pluck('name')->sort()->values()->all())->toBe(['@', 'app'])->and($a->wants('preview'))->toBeTrue()
        ->and($refused->hosts()->sole()->preview_enabled)->toBeFalse();
    // Coupée à la main ensuite : la synchronisation ne la rallume pas.
    $a->hosts()->update(['preview_enabled' => false]);
    ($this->sync)($this->dokploy);
    expect($a->hosts()->where('preview_enabled', true)->count())->toBe(0);
});

it('active les captures des domaines importés avant cette version', function () {
    $old = $this->ws->domains()->create(['fqdn' => 'ancien.test', 'unicode' => 'ancien.test', 'services' => ['alerts' => true]]);
    $off = $this->ws->domains()->create(['fqdn' => 'refus.test', 'unicode' => 'refus.test', 'services' => ['preview' => false]]);
    foreach ([[$old, '@'], [$old, 'www'], [$off, '@']] as [$d, $name]) {
        $d->hosts()->create(['name' => $name, 'target' => 'dokploy']);
    }
    (require database_path('migrations/2026_12_31_100000_enable_previews_on_imported_domains.php'))->up();
    expect($old->hosts()->where('preview_enabled', true)->pluck('name')->all())->toBe(['@'])->and($old->fresh()->services)->toMatchArray(['alerts' => true, 'preview' => true])
        ->and($off->hosts()->sole()->preview_enabled)->toBeFalse();
});

it('surveille tous les sites importés et respecte un arrêt à la main', function () {
    ($this->routes)(['a.test', 'ws.a.test']);
    ($this->sync)($this->dokploy);
    app(Discovery::class)->import($this->ws, ['a.test']);
    $d = Domain::sole();
    $on = fn () => $d->hosts()->where('monitor_enabled', true)->pluck('name')->all();
    expect($on())->toBe(['@', 'ws'])->and($d->wants('monitoring'))->toBeTrue();
    foreach ($d->hosts as $h) {
        as_user($this->user)->patch("/domaines/{$d->id}/hotes/{$h->id}", ['monitor_enabled' => false])->assertSessionHasNoErrors();
    }
    ($this->auto)();
    ($this->sync)($this->dokploy);
    expect($on())->toBe([]);
});

it('allume la surveillance des sites importés avant cette version, sauf arrêt à la main', function () {
    $d = $this->ws->domains()->create(['fqdn' => 'ancien.test', 'unicode' => 'ancien.test', 'services' => ['alerts' => true]]);
    $d->hosts()->create(['name' => 'a', 'target' => 'dokploy']);
    $d->hosts()->create(['name' => 'b', 'target' => 'dokploy', 'next_check_at' => now()]);
    (require database_path('migrations/2026_12_31_120000_monitor_every_imported_site.php'))->up();
    expect($d->hosts()->where('monitor_enabled', true)->pluck('name')->all())->toBe(['a'])->and($d->fresh()->wants('monitoring'))->toBeTrue();
});

it('associe en lecture les domaines déjà présents chez Resend', function () {
    ($this->auto)();
    $remote = fn (string $name, string $status) => ['id' => $name, 'name' => $name, 'status' => $status, 'region' => 'eu-west-1', 'records' => []];
    Simulator::set(['resend/domains' => ['1' => $remote('app.a.test', 'verified'), '2' => $remote('a.test', 'failed'), '3' => $remote('inconnu.test', 'verified')]]);
    app(Discovery::class)->import($this->ws, ['a.test']);
    $resend = connect($this->ws, 'resend');
    ($this->sync)($resend);
    ($this->sync)($resend);
    $d = Domain::where('fqdn', 'a.test')->sole();
    expect($d->mailDomains()->orderBy('id')->pluck('status', 'fqdn')->all())->toBe(['a.test' => 'failed', 'app.a.test' => 'verified'])
        ->and($d->mailDomains()->whereNotNull('key_secret')->orWhereNotNull('from_address')->count())->toBe(0)
        ->and(Simulator::log('#^(POST|PATCH|PUT|DELETE) resend#'))->toBeEmpty();
    as_user($this->user)->get('/messagerie')->assertInertia(fn ($p) => $p->has('domains', 2)->where('elsewhere', ['inconnu.test']));
    // Repéré ne veut pas dire activé : modifier le site ne prépare ni clé ni DNS d'envoi.
    as_user($this->user)->get("/domaines/{$d->id}/configurer")->assertInertia(fn ($p) => $p->where('initial.mail.enabled', false));
});

it('suit la délégation publique : détache une zone qui ne répond plus et retrouve celle en service', function () {
    $check = fn (Domain $d) => app()->call([new CheckDomain($d->id), 'handle']);
    $before = count(Simulator::log('#^(POST|PUT|PATCH|DELETE)#'));
    app(Discovery::class)->import($this->ws, ['a.test']);
    $d = Domain::sole();
    $check($d);
    expect($d->zone()->sole()->connection_id)->toBe($this->gandi->id);
    Simulator::set(['registrar/a.test/ns' => ['x.ns.cloudflare.com', 'y.ns.cloudflare.com']]);
    $check($d);
    expect($d->fresh()->zone->only('connection_id', 'status'))->toBe(['connection_id' => null, 'status' => 'local'])->and($d->fresh()->protection()['level'])->toBe('elsewhere');
    // Acheté ailleurs, mais zone hébergée ici : aucun registrar relié, la zone est quand même retrouvée.
    $d->update(['registrar_id' => null]);
    Simulator::set(['registrar/a.test/ns' => ['ns1.gandi.net']]);
    $check($d);
    expect($d->fresh()->zone->only('connection_id', 'status'))->toBe(['connection_id' => $this->gandi->id, 'status' => 'active'])
        ->and(count(Simulator::log('#^(POST|PUT|PATCH|DELETE)#')))->toBe($before);
});

it('n’importe rien tant que la synchronisation automatique est coupée', function () {
    ($this->sync)($this->dokploy);
    expect(Domain::count())->toBe(0);
});

it('relie seul les nouveaux domaines et routes, sans rien écrire à distance', function () {
    ($this->auto)();
    $writes = fn () => count(Simulator::log('#^(POST|PUT|PATCH|DELETE)#'));
    $before = $writes();
    ($this->sync)($this->dokploy);
    $d = Domain::where('fqdn', 'a.test')->sole();
    expect($d->registrar_id)->toBe($this->gandi->id)->and($d->state)->toBe('active')->and($d->hosts->pluck('path', 'name')->all())->toBe(['@' => '/', 'app' => '/'])
        ->and($d->zone->remote_id)->toBe('a.test')
        // Délégué ailleurs : la zone du registrar ne répond pas, elle ne doit pas être présentée comme la vraie.
        ->and(Domain::where('fqdn', 'ailleurs.test')->sole()->zone)->toBeNull()
        ->and(Domain::where('fqdn', 'orphelin.test')->sole()->registrar_id)->toBeNull();
    ($this->routes)(['a.test/api', 'a.test', 'app.a.test', 'x.orphelin.test', 'nouveau.a.test']);
    ($this->sync)($this->dokploy);
    ($this->sync)($this->dokploy);
    expect($d->hosts()->pluck('name')->all())->toBe(['@', 'app', 'nouveau'])->and(Domain::count())->toBe(4)->and($writes())->toBe($before);
});

it('ne ramène ni un domaine refusé, ni une fiche ou une route retirée', function () {
    as_user($this->user)->post('/domaines/import', ['domains' => ['a.test', 'orphelin.test'], 'auto' => true])->assertRedirect();
    ($this->sync)($this->gandi);
    ($this->sync)($this->dokploy);
    expect(Domain::orderBy('fqdn')->pluck('fqdn')->all())->toBe(['a.test', 'orphelin.test']);
    $a = Domain::where('fqdn', 'a.test')->sole();
    $h = $a->hosts()->where('name', 'app')->sole();
    as_user($this->user)->post("/domaines/{$a->id}/hotes/{$h->id}/detacher", ['remote' => false])->assertRedirect();
    $o = Domain::where('fqdn', 'orphelin.test')->sole();
    as_user($this->user)->delete("/domaines/{$o->id}", ['confirm' => 'orphelin.test'])->assertRedirect();
    ($this->sync)($this->dokploy);
    expect(Domain::sole()->hosts->pluck('name')->all())->toBe(['@']);
    // Un import demandé à la main annule le retrait.
    as_user($this->user)->post('/domaines/import', ['domains' => ['orphelin.test']])->assertRedirect();
    expect(Domain::where('fqdn', 'orphelin.test')->sole()->hosts)->toHaveCount(1);
});

it('garde une destination choisie et attend la fin d’une opération', function () {
    ($this->auto)();
    $d = $this->ws->domains()->create(['fqdn' => 'a.test', 'unicode' => 'a.test']);
    $d->hosts()->create(['name' => 'app', 'target' => 'external', 'address' => '9.9.9.9']);
    $op = $d->operations()->create(['workspace_id' => $this->ws->id, 'type' => 'setup', 'title' => 'x', 'status' => 'waiting', 'plan' => [], 'plan_hash' => 'x']);
    ($this->sync)($this->dokploy);
    expect($d->hosts()->count())->toBe(1);
    $op->update(['status' => 'succeeded']);
    ($this->sync)($this->dokploy);
    expect($d->hosts()->pluck('target', 'name')->all())->toBe(['@' => 'dokploy', 'app' => 'external']);
});

it('suit le passage à Cloudflare et dit quels sites sont protégés', function () {
    ($this->auto)();
    ($this->sync)($this->dokploy);
    $level = fn () => Domain::where('fqdn', 'a.test')->sole()->protection()['level'];
    expect($level())->toBe('none');
    $record = fn (string $id, string $name, bool $proxied) => ['id' => $id, 'type' => 'A', 'name' => $name, 'content' => '1.1.1.1', 'ttl' => 1, 'proxied' => $proxied];
    $cf = connect($this->ws, 'cloudflare');
    $publish = function (string $status, bool $root, bool $app) use ($cf, $record): void {
        Simulator::set(['zones/z1' => ['records' => ['r1' => $record('r1', 'a.test', $root), 'r2' => $record('r2', '*.a.test', $app)]] + Simulator::zone('z1', 'a.test', $status)]);
        ($this->sync)($cf);
        ($this->sync)($cf);
    };
    // Tant que la délégation n'est pas faite, la zone du registrar reste celle qui répond.
    $publish('pending', true, true);
    expect(Domain::where('fqdn', 'a.test')->sole()->dns_id)->toBe($this->gandi->id);
    $publish('active', true, false);
    $d = Domain::where('fqdn', 'a.test')->sole();
    expect($d->dns_id)->toBe($cf->id)->and($d->protection())->toBe(['level' => 'partial', 'proxied' => 1, 'sites' => 2])->and($d->zone->versions()->count())->toBeGreaterThan(0);
    foreach ([[true, 'protected'], [false, 'dns']] as [$on, $expected]) {
        $publish('active', $on, $on);
        $this->artisan('domains:check');
        expect($level())->toBe($expected);
    }
});

it('réserve la synchronisation automatique au propriétaire', function () {
    as_user(member($this->ws))->put('/connexions/automatique', ['enabled' => true])->assertForbidden();
    as_user($this->user)->put('/connexions/automatique', ['enabled' => true])->assertRedirect();
    expect($this->ws->refresh()->setting('auto_sync'))->toBeTrue()->and(Domain::count())->toBe(4);
    foreach (['connections:sync', 'domains:check', 'search:refresh'] as $command) {
        $this->artisan($command)->assertSuccessful();
    }
});

it('rattache domaines, zones et routes à une connexion recréée', function () {
    ($this->auto)();
    $cf = connect($this->ws, 'cloudflare');
    ($this->sync)($this->gandi);
    ($this->sync)($this->dokploy);
    $gandi = Domain::where('fqdn', 'a.test')->sole();
    $d = managed($this->ws, 'reco.test');
    foreach ([$cf, $this->gandi, $this->dokploy] as $c) {
        as_user($this->user)->delete("/connexions/{$c->id}")->assertRedirect();
    }
    [$cf2, $gandi2, $dokploy2] = [connect($this->ws, 'cloudflare', 'Neuve'), connect($this->ws, 'gandi', 'Neuf'), connect($this->ws, 'dokploy', 'Neuf')];
    expect($d->refresh()->dns_id)->toBe($cf2->id)->and($d->zone()->sole()->connection_id)->toBe($cf2->id)->and($d->zone()->sole()->status)->toBe('active')
        ->and($gandi->refresh()->registrar_id)->toBe($gandi2->id)->and($gandi->zone()->sole()->connection_id)->toBe($gandi2->id)
        ->and($gandi->hosts()->pluck('connection_id')->unique()->all())->toBe([$dokploy2->id]);
});

it('montre les sites non suivis, puis les suit et les surveille à la demande', function () {
    ($this->routes)(['a.test', 'app.a.test', 'retire.a.test', 'app.a.test/api']);
    ($this->sync)($this->dokploy);
    // Synchronisation automatique coupée, surveillance refusée autrefois et opération en échec : les causes d'un oubli silencieux.
    $d = $this->ws->domains()->create(['fqdn' => 'a.test', 'unicode' => 'a.test', 'services' => ['monitoring' => false]]);
    $d->hosts()->create(['name' => '@', 'target' => 'dokploy', 'monitor_enabled' => false]);
    $d->operations()->create(['workspace_id' => $this->ws->id, 'type' => 'setup', 'title' => 'x', 'status' => 'failed', 'plan' => [], 'plan_hash' => 'x']);
    Discovery::ignore($this->ws, ['retire.a.test']);
    $this->ws->domains()->create(['fqdn' => 'autre.a.test', 'unicode' => 'autre.a.test']);
    $zone = $d->zone()->create(['status' => 'local']);
    foreach ([['A', 'blog', '8.8.8.8'], ['CNAME', 'boutique', 'shops.exemple.test'], ['A', 'autre', '8.8.8.8'], ['A', 'prive', '10.0.0.1'], ['A', 'mail', '8.8.8.8'], ['A', 'relais', '8.8.8.8'], ['MX', '@', 'relais.a.test'], ['CNAME', 'x._domainkey', 'dkim.exemple.test'], ['A', '*', '8.8.8.8'], ['A', 'app', '8.8.8.8'], ['TXT', 'texte', 'x']] as [$type, $name, $content]) {
        $zone->records()->create(['type' => $type, 'name' => $name, 'content' => $content, 'ttl' => 1]);
    }

    as_user($this->user)->get("/domaines/{$d->id}")->assertInertia(fn ($p) => $p->has('sites', 1)->where('card.unmonitored', 1)
        ->where('untracked', fn ($u) => collect($u)->pluck('suggested', 'name')->all() === ['app' => true, 'retire' => false, 'blog' => false, 'boutique' => false]));

    as_user($this->user)->post("/domaines/{$d->id}/sites", ['sites' => ['@', 'app', 'retire', 'blog', 'mail', 'inconnu']])->assertRedirect()->assertSessionHasNoErrors();
    expect($d->hosts()->where('monitor_enabled', true)->whereNotNull('next_check_at')->pluck('target', 'name')->all())->toBe(['@' => 'dokploy', 'app' => 'dokploy', 'blog' => 'external', 'retire' => 'dokploy'])
        ->and($d->hosts()->where('name', 'blog')->value('address'))->toBe('8.8.8.8')
        ->and($d->fresh()->state)->toBe('active')->and($d->fresh()->wants('monitoring'))->toBeTrue()
        ->and($this->ws->refresh()->setting('ignored'))->toBe([])
        ->and(array_column(app(Discovery::class)->untracked($d->fresh()), 'name'))->toBe(['boutique']);
    as_user($this->user)->post("/domaines/{$d->id}/sites", ['sites' => ['inconnu']])->assertRedirect();
    expect($d->hosts()->count())->toBe(4);
    as_user($this->user)->get('/domaines?q=blog.a')->assertInertia(fn ($p) => $p->has('domains.data', 1)->where('domains.data.0.sites', 4));
});

it('ne suit aucun site pendant une opération, sur une fiche archivée ou pour un membre', function () {
    $d = $this->ws->domains()->create(['fqdn' => 'a.test', 'unicode' => 'a.test', 'archived_at' => now()]);
    as_user($this->user)->post("/domaines/{$d->id}/sites", ['sites' => ['app']])->assertStatus(409);
    as_user($this->user)->get("/domaines/{$d->id}")->assertInertia(fn ($p) => $p->where('untracked', []));
    $d->update(['archived_at' => null]);
    $d->operations()->create(['workspace_id' => $this->ws->id, 'type' => 'setup', 'title' => 'x', 'status' => 'running', 'plan' => [], 'plan_hash' => 'x']);
    as_user($this->user)->post("/domaines/{$d->id}/sites", ['sites' => ['app']])->assertStatus(409);
    $project = $this->ws->projects()->create(['name' => 'P']);
    $d->update(['project_id' => $project->id]);
    $member = member($this->ws, $project->id, 'editor');
    as_user($member)->post("/domaines/{$d->id}/sites", ['sites' => ['app']])->assertForbidden();
    as_user($member)->get("/domaines/{$d->id}")->assertInertia(fn ($p) => $p->where('untracked', []));
    expect($d->hosts()->count())->toBe(0);
});
