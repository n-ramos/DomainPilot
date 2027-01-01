<?php

use App\Application\Monitoring\Checker;
use App\Application\Operations\RunOperation;
use App\Application\Update;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\S3\Signature;
use App\Infrastructure\Demo\Simulator;
use App\Models\Connection;
use App\Models\Quote;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// Chaque test ici arrête une modification du code que le reste de la suite laissait passer.

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
});

it('ne commande pas si la devise ou l’option de confidentialité diffère de l’accord', function (array $approved) {
    $gandi = connect($this->ws, 'gandi');
    $offer = as_user($this->user)->postJson('/domaines/devis', ['fqdn' => 'accord.test', 'buy' => true])->json('offers.0');
    $config = config_for('accord.test', ['mode' => 'buy', 'registrar_id' => $gandi->id, 'quote_id' => $offer['quote_id'], 'profile' => 'reserved']);
    $quote = Quote::findOrFail($offer['quote_id']);
    $quote->update(['data' => $approved + $quote->data]);
    expect(step(launch($this->user, $config), 'purchase')->message)->toContain('Le prix a changé')->and(Simulator::state()['orders'])->toBe([]);
})->with([[['currency' => 'USD']], [['privacy_price' => 7.5]]]);

it('n’accepte pas un ancien accord pour un autre changement DNS', function () {
    dokploy_server();
    $dokploy = connect($this->ws, 'dokploy');
    managed($this->ws, 'perime.test', [['type' => 'A', 'name' => '@', 'content' => '9.9.9.9']]);
    $d = $this->ws->domains()->firstOrFail();
    $op = reconfigure($d, ['services' => ['cloudflare' => true], 'hosts' => [['name' => '@', 'target' => 'dokploy', 'connection_id' => $dokploy->id, 'service_type' => 'application', 'service_id' => 'app1', 'port' => 80, 'https' => true]]]);
    $dns = step($op, 'dns');
    expect($dns->status)->toBe('action_required');
    $dns->update(['status' => 'pending', 'input' => ['approved_hash' => str_repeat('0', 64)] + $dns->input]);
    $op->update(['status' => 'queued']);
    RunOperation::dispatchSync($op->id);
    expect(step($op, 'dns')->status)->toBe('action_required')->and(Simulator::published('A', 'perime.test'))->toBe(['9.9.9.9']);
});

it('exige une identité confirmée pour chaque route sensible', function () {
    $guarded = fn (string $name) => in_array('password.confirm', Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [], true);
    foreach (['operations.approve', 'domains.configure', 'domains.destroy', 'hosts.detach', 'hosts.environment.apply', 'hosts.redeploy', 'turnstile.reveal', 'turnstile.rotate', 'update.store', 'storage.download'] as $name) {
        expect($guarded($name))->toBeTrue($name);
    }
});

it('lit toutes les pages de domaines et d’entrées', function () {
    $c = new Connection(['provider' => 'gandi', 'base_url' => 'https://vrai.exemple.fr', 'credentials' => ['token' => 'x'], 'meta' => []]);
    $set = fn (int $i) => ['rrset_name' => "h{$i}", 'rrset_type' => 'A', 'rrset_ttl' => 300, 'rrset_values' => ['1.1.1.1']];
    $domain = fn (int $i) => ['fqdn' => "d{$i}.fr"];
    Http::fake(fn ($r) => Http::response(array_map(str_contains($r->url(), 'records') ? $set : $domain, $r['page'] == 1 ? range(1, 100) : [101])));
    $gandi = Connectors::registrar($c);
    expect($gandi->domains())->toHaveCount(101)->and($gandi->records('a.fr', 'a.fr'))->toHaveCount(101);
});

it('lit toutes les pages d’une zone Cloudflare', function () {
    $c = new Connection(['provider' => 'cloudflare', 'base_url' => 'https://vrai.exemple.fr', 'credentials' => ['token' => 'x'], 'meta' => []]);
    Http::fake(fn ($r) => Http::response(['success' => true, 'result' => [['id' => 'r'.$r['page'], 'type' => 'A', 'name' => "h{$r['page']}.a.fr", 'content' => '1.1.1.1', 'ttl' => 1]], 'result_info' => ['total_pages' => 2]]));
    expect(Connectors::dns($c)->records('z', 'a.fr'))->toHaveCount(2);
});

it('réserve la référence visuelle aux éditeurs', function (string $role, int $status) {
    $d = managed($this->ws, 'visuel.test');
    $project = $this->ws->projects()->create(['name' => 'P']);
    $d->update(['project_id' => $project->id]);
    $p = $d->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1'])->previews()->create(['status' => 'success', 'format' => 'desktop', 'file' => 'x', 'captured_at' => now()]);
    as_user(member($this->ws, $project->id, $role))->post("/apercus/{$p->id}/reference")->assertStatus($status);
})->with([['viewer', 403], ['editor', 302]]);

it('ne propose ni une version plus ancienne, ni une installation déjà lancée', function () {
    $check = ['latest' => '0.0.1', 'server' => 'S', 'backup' => true];
    Cache::put('domainpilot:update:check', $check);
    expect(Update::available())->toBeNull();
    Cache::put('domainpilot:update:check', ['latest' => '99.0.0'] + $check);
    expect(Update::notice()['ready'])->toBeTrue();
    Update::begin('99.0.0', 1, 'c');
    expect(Update::notice()['ready'])->toBeFalse();
});

it('ne suit aucun site tant qu’une opération n’est pas finie', function (string $status) {
    $d = managed($this->ws, 'occupe.test');
    $d->operations()->create(['workspace_id' => $this->ws->id, 'title' => 'x', 'type' => 'setup', 'status' => $status, 'plan' => [], 'plan_hash' => 'x']);
    as_user($this->user)->post("/domaines/{$d->id}/sites", ['sites' => ['www']])->assertStatus(409);
})->with(['running', 'queued', 'waiting']);

it('retente plus tard quand le domaine est déjà occupé', function () {
    $d = managed($this->ws, 'verrou.test');
    $op = $d->operations()->create(['workspace_id' => $this->ws->id, 'title' => 'x', 'type' => 'setup', 'status' => 'queued', 'plan' => [], 'plan_hash' => 'x']);
    Cache::lock("operation:domain:{$d->id}", 60)->get();
    $job = (new RunOperation($op->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertReleased(15);
});

it('signe le port dans une adresse de téléchargement', function () {
    $this->travelTo('2027-01-01 00:00:00');
    $sign = fn (string $url) => Str::after((new Signature('id', 'secret', 'fr-par'))->presign($url, 60), 'X-Amz-Signature=');
    expect($sign('https://s3.test:8443/b/f'))->not->toBe($sign('https://s3.test/b/f'));
});

it('ignore un domaine offert sans nom chez Hostinger', function () {
    $c = new Connection(['provider' => 'hostinger', 'base_url' => 'https://vrai.exemple.fr', 'credentials' => ['token' => 'x'], 'meta' => []]);
    Http::fake(['*' => Http::response([['domain' => null, 'status' => 'active'], ['domain' => 'a.fr', 'status' => 'active']])]);
    expect(array_column(Connectors::registrar($c)->domains(), 'fqdn'))->toBe(['a.fr']);
});

it('dit qu’un certificat est expiré sans compter de jours négatifs', function () {
    $d = managed($this->ws, 'perime.test');
    $h = $d->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1', 'monitor_enabled' => true]);
    Simulator::set(['sites/perime.test' => ['status' => 200, 'certificate' => now()->subDays(3)->toIso8601String()]]);
    app(Checker::class)->host($h);
    expect($h->incidents()->where('kind', 'certificate')->value('message'))->toBe('Certificat de perime.test : expiré.');
});
