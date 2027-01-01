<?php

use App\Application\Dns\ZoneService;
use App\Domain\Dns\Record;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Demo\Simulator;
use App\Models\Operation;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
    $this->domain = managed($this->ws, 'zone.test', [
        ['type' => 'A', 'name' => '@', 'content' => '1.1.1.1'], ['type' => 'MX', 'name' => '@', 'content' => 'mx.fournisseur.test', 'priority' => 10],
        ['type' => 'TXT', 'name' => '@', 'content' => '"v=spf1 include:fournisseur.test ~all"'], ['type' => 'TXT', 'name' => 'k1._domainkey', 'content' => '"v=DKIM1; p=abc" "def"'],
    ]);
});

function preview(array $body, int $status = 200): array
{
    return as_user(test()->user)->postJson('/domaines/'.test()->domain->id.'/zone/previsualiser', $body)->assertStatus($status)->json();
}

function apply_zone(array $p)
{
    return as_user(test()->user)->from('/')->post('/domaines/'.test()->domain->id.'/zone/appliquer', ['changes' => $p['changes'], 'target_hash' => $p['target_hash']]);
}

it('crée, modifie puis supprime chaque type d’entrée', function (array $new, string $next) {
    $p = preview(['upsert' => [$new]]);
    expect($p['blocked'])->toBeFalse();
    apply_zone($p)->assertSessionHasNoErrors();
    $find = fn () => $this->domain->zone->records()->where('type', $new['type'])->where('name', $new['name'])->first();
    expect($find()?->remote_id)->not->toBeNull();
    apply_zone(preview(['upsert' => [['replaces' => $find()->toArray(), 'content' => $next] + $new]]))->assertSessionHasNoErrors();
    expect($find()->content)->toBe($next);
    apply_zone(preview(['delete' => [$find()->toArray()]]))->assertSessionHasNoErrors();
    expect($find())->toBeNull()->and($this->domain->zone->versions()->count())->toBe(3);
})->with([
    [['type' => 'A', 'name' => 'a', 'content' => '1.0.0.1', 'proxied' => true], '1.0.0.2'], [['type' => 'AAAA', 'name' => 'b', 'content' => '2606:4700::1'], '2606:4700::2'],
    [['type' => 'CNAME', 'name' => 'www', 'content' => 'zone.test'], 'autre.test'], [['type' => 'TXT', 'name' => 'txt', 'content' => 'bonjour'], 'au revoir'],
    [['type' => 'MX', 'name' => 'sub', 'content' => 'mx.sub.test', 'priority' => 5], 'mx2.sub.test'], [['type' => 'SRV', 'name' => '_sip._tcp', 'content' => '5 5060 sip.zone.test', 'priority' => 1], '5 5061 sip.zone.test'],
    [['type' => 'CAA', 'name' => 'caa', 'content' => '0 issue "letsencrypt.org"'], '0 issue "pki.goog"'], [['type' => 'NS', 'name' => 'dele', 'content' => 'ns1.dele.test'], 'ns2.dele.test'],
]);

it('refuse les conflits et les valeurs invalides avant tout envoi', function () {
    expect(preview(['upsert' => [['type' => 'CNAME', 'name' => '@', 'content' => 'x.test']]])['blocked'])->toBeTrue()
        ->and(preview(['upsert' => [['type' => 'TXT', 'name' => '@', 'content' => 'v=spf1 -all']]])['blocked'])->toBeTrue();
    preview(['upsert' => [['type' => 'A', 'name' => 'x', 'content' => 'pas-une-ip']]], 422);
    preview(['upsert' => [['type' => 'CNAME', 'name' => 'mail', 'content' => 'x.test', 'proxied' => true]]], 422);
    expect(Simulator::log('#^(POST|PUT|DELETE) cloudflare#'))->toBe([]);
});

it('bloque l’écriture si la zone a changé entre l’aperçu et l’approbation', function () {
    $p = preview(['upsert' => [['type' => 'A', 'name' => 'neuf', 'content' => '1.0.0.1']]]);
    $id = $this->domain->zone->remote_id;
    Simulator::set(["zones/{$id}/records/ext" => ['id' => 'ext', 'type' => 'A', 'name' => 'externe.zone.test', 'content' => '1.0.0.9', 'ttl' => 1]]);
    apply_zone($p)->assertSessionHasErrors('changes');
    expect(Simulator::log('#^(POST|PUT|DELETE) cloudflare#'))->toBe([])
        ->and($this->domain->zone->records()->where('name', 'externe')->exists())->toBeTrue()
        ->and($this->domain->auditLogs()->where('action', 'dns.drift')->exists())->toBeTrue();
});

it('restaure une version sans toucher aux NS de la racine', function () {
    apply_zone(preview(['delete' => [['type' => 'MX', 'name' => '@', 'content' => 'mx.fournisseur.test', 'priority' => 10]]]))->assertSessionHasNoErrors();
    expect($this->domain->zone->records()->where('type', 'MX')->exists())->toBeFalse();
    $v = $this->domain->zone->versions()->latest('id')->first();
    $p = as_user($this->user)->postJson("/domaines/{$this->domain->id}/zone/versions/{$v->id}")->assertOk()->json();
    expect($p['changes'])->toHaveCount(1);
    apply_zone($p)->assertSessionHasNoErrors();
    expect($this->domain->zone->records()->where('type', 'MX')->value('content'))->toBe('mx.fournisseur.test');
});

it('préviens quand la réception d’emails est touchée', function () {
    $p = preview(['delete' => [['type' => 'MX', 'name' => '@', 'content' => 'mx.fournisseur.test', 'priority' => 10]]]);
    expect(array_column($p['issues'], 'code'))->toContain('mx');
});

it('exporte puis relit la zone en JSON et en BIND', function (string $format) {
    $body = as_user($this->user)->get("/domaines/{$this->domain->id}/zone/export/{$format}")->assertOk()->getContent();
    $rows = as_user($this->user)->postJson("/domaines/{$this->domain->id}/zone/lire", ['content' => $body])->assertOk()->json('records');
    $keys = fn ($r) => collect($r)->map(fn ($x) => Record::make((array) $x)->key())->sort()->values()->all();
    expect($keys($rows))->toBe($keys($this->domain->zone->records->map->toArray()));
})->with(['json', 'bind']);

it('n’envoie pas deux fois une création dont la réponse a été perdue', function () {
    $p = preview(['upsert' => [['type' => 'A', 'name' => 'lent', 'content' => '1.0.0.1']]]);
    Simulator::fail('#^POST cloudflare.sim.test/client/v4/zones/.+/dns_records#', 'lost');
    $r = apply_zone($p);
    $op = Operation::first();
    $r->assertRedirect("/operations/{$op->id}");
    expect(advance($op)->status)->toBe('succeeded')
        ->and(Simulator::log('#^POST cloudflare.sim.test/client/v4/zones/.+/dns_records#'))->toHaveCount(1);
});

it('reconnaît sa propre écriture en TTL automatique, jamais celle d’un autre', function (string $provider, int $ttl, string $write, bool $drift) {
    $c = connect($this->ws, $provider);
    Simulator::set(Simulator::double($provider)::emptyZone('auto.test'));
    $api = Connectors::dns($c);
    $id = $api->findZone('auto.test')['id'];
    $this->domain = $this->ws->domains()->create(['fqdn' => 'auto.test', 'unicode' => 'auto.test', 'dns_id' => $c->id]);
    $this->domain->zone()->create(['connection_id' => $c->id, 'remote_id' => $id, 'status' => 'active', 'complete' => true]);
    $new = ['type' => 'A', 'name' => 'neuf', 'content' => '1.0.0.1', 'ttl' => 1];
    $p = preview(['upsert' => [$new]]);
    // L'aperçu montre le TTL qui sera réellement publié.
    expect($p['changes'][0]['after']['ttl'])->toBe($ttl);
    Simulator::fail($write, 'lost');
    apply_zone($p);
    if ($drift) {
        $current = $api->records($id, 'auto.test')[0];
        $api->applyChange($id, 'auto.test', ['op' => 'update', 'before' => $current->toArray(), 'after' => $current->with(['ttl' => 7200])->toArray()]);
    }
    $op = advance(Operation::latest('id')->first());
    expect($op->status)->toBe($drift ? 'action_required' : 'succeeded')->and(Simulator::log($write))->toHaveCount($drift ? 2 : 1);
})->with([['gandi', 300, '#^PUT gandi.sim.test/v5/livedns#'], ['infomaniak', 3600, '#^(POST|PUT) infomaniak.sim.test/.*/records#']])->with(['réponse perdue' => false, 'TTL modifié ailleurs' => true]);

it('tient une zone externe localement sans prétendre l’avoir modifiée', function () {
    $this->domain = $this->ws->domains()->create(['fqdn' => 'externe.test', 'unicode' => 'externe.test']);
    $p = preview(['upsert' => [['type' => 'A', 'name' => '@', 'content' => '1.1.1.1']]]);
    expect($p['remote'])->toBeFalse();
    apply_zone($p)->assertSessionHasNoErrors();
    expect(Operation::latest('id')->first()->steps->first()->message)->toContain('À reporter');
});

it('relit et journalise une écriture interrompue en cours de route', function () {
    $old = $this->domain->zone->records()->where('type', 'A')->first();
    $p = preview(['upsert' => [['type' => 'AAAA', 'name' => 'b', 'content' => '2606:4700::1111']], 'delete' => [$old->toArray()]]);
    Simulator::fail('#^POST cloudflare.sim.test/client/v4/zones/zone-zone.test/dns_records#', 403);
    apply_zone($p)->assertSessionHasErrors('changes');
    $log = $this->domain->auditLogs()->where('action', 'dns.update')->sole();
    expect(Simulator::published('A', 'zone.test'))->toBe([])->and($this->domain->zone->records()->where('type', 'A')->exists())->toBeFalse()
        ->and($log->summary)->toContain('en partie')->and($log->before['changes'])->toHaveCount(1);
    // La suppression vient d'ici : elle n'est pas attribuée à quelqu'un d'autre.
    expect(app(ZoneService::class)->sync($this->domain->zone()->first()))->toBeFalse();
});

it('verrouille la zone avant de remplacer sa copie locale', function () {
    DB::enableQueryLog();
    app(ZoneService::class)->sync($this->domain->zone()->first());
    $sql = array_column(DB::getQueryLog(), 'query');
    $at = fn (string $re) => array_key_first(preg_grep($re, $sql)) ?? PHP_INT_MAX;
    expect($at('/"dns_zones".*for update/'))->toBeLessThan($at('/^delete from "dns_records"/'));
});

it('liste les zones sans requête supplémentaire par domaine', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        as_user($this->user)->get('/zones-dns')->assertOk();

        return count(DB::getQueryLog());
    };
    $one = $count();
    managed($this->ws, 'deux.test');
    managed($this->ws, 'trois.test');
    expect($count())->toBe($one);
});

/** Zone Gandi où une valeur TXT en TTL 10800 existe déjà. */
function txt_at_gandi(): Closure
{
    $c = connect(test()->ws, 'gandi');
    Simulator::set(['livedns/jeu.test' => ['@/TXT' => ['rrset_name' => '@', 'rrset_type' => 'TXT', 'rrset_ttl' => 10800, 'rrset_values' => ['"v=spf1 -all"']]]]);
    test()->domain = test()->ws->domains()->create(['fqdn' => 'jeu.test', 'unicode' => 'jeu.test', 'dns_id' => $c->id]);
    test()->domain->zone()->create(['connection_id' => $c->id, 'remote_id' => 'jeu.test', 'status' => 'active', 'complete' => true]);

    return fn () => collect(Connectors::dns($c)->records('jeu.test', 'jeu.test'))->mapWithKeys(fn (Record $r) => [$r->content => $r->ttl])->all();
}

it('garde le TTL des voisines quand Gandi le partage, ou montre qu’il change', function (int $ttl, int $published, int $changes) {
    $read = txt_at_gandi();
    $p = preview(['upsert' => [['type' => 'TXT', 'name' => '@', 'content' => 'verification=1', 'ttl' => $ttl]]]);
    expect($p['changes'])->toHaveCount($changes);
    Simulator::fail('#^PUT gandi.sim.test/v5/livedns#', 'lost');
    apply_zone($p);
    expect(advance(Operation::latest('id')->first())->status)->toBe('succeeded')
        ->and($read())->toBe(['v=spf1 -all' => $published, 'verification=1' => $published]);
})->with(['automatique' => [1, 10800, 1], 'choisi' => [600, 600, 2]]);

it('ne retire jamais une valeur Gandi pendant sa modification', function () {
    $read = txt_at_gandi();
    $before = Connectors::dns($this->domain->zone->connection)->records('jeu.test', 'jeu.test')[0];
    apply_zone(preview(['upsert' => [['type' => 'TXT', 'name' => '@', 'content' => 'v=spf1 ~all', 'ttl' => 1, 'replaces' => $before->toArray()]]]))->assertSessionHasNoErrors();
    expect(array_keys($read()))->toBe(['v=spf1 ~all'])->and(Simulator::log('#^DELETE gandi.sim.test#'))->toBe([]);
});
