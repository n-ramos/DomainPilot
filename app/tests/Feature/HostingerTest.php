<?php

use App\Domain\Dns\Record;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Hostinger\Hostinger;
use App\Infrastructure\Demo\Simulator;
use App\Models\Connection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
});

/** Adaptateur face à des réponses au format d'openapi.json 11.2.0. @param array<string, mixed> $fakes chemin => corps ou réponse */
function hostinger(array $fakes): Hostinger
{
    Http::fake(array_combine(array_map(fn ($p) => 'developers.hostinger.com/api/'.$p, array_keys($fakes)), $fakes));

    return new Hostinger(new Connection(['provider' => 'hostinger', 'credentials' => ['token' => 'jeton']]));
}

function caught(callable $run): ApiException
{
    try {
        $run();
    } catch (ApiException $e) {
        return $e;
    }
    throw new RuntimeException('Aucune erreur levée.');
}

/** @return array<string, mixed> */
function year_price(string $name, int $first, int $renewal, string $currency = 'EUR', int $period = 1): array
{
    return ['name' => $name, 'prices' => [['id' => "item{$name}{$currency}", 'currency' => $currency, 'price' => $renewal, 'first_period_price' => $first, 'period' => $period, 'period_unit' => 'year']]];
}

it('lit le prix exact de l’extension, en centimes', function () {
    $api = hostinger([
        'domains/v1/availability' => [['domain' => 'site.com', 'is_available' => true, 'is_premium' => false, 'restriction' => 'Règle.']],
        'billing/v1/catalog*' => [year_price('.COMPANY', 100, 100), year_price('.COM.BR', 200, 200), year_price('.COM Transfer', 300, 300), year_price('.COM', 1700, 3100, period: 2), year_price('.COM', 899, 1599)],
    ]);
    expect($api->check('site.com'))->toMatchArray(['available' => true, 'currency' => 'EUR', 'first_year' => 8.99, 'renewal' => 15.99, 'taxes_included' => false, 'item_id' => 'item.COMEUR'])
        ->and($api->check('site.com')['note'])->toContain('Règle.');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->data() === ['domain' => 'site', 'tlds' => ['com']]);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'category=DOMAIN&name=.COM'));
});

it('n’invente aucun prix', function (array $row, array $catalog, ?bool $available) {
    $offer = hostinger(['domains/v1/availability' => [$row], 'billing/v1/catalog*' => Http::response($catalog)])->check('site.com');
    expect($offer)->toMatchArray(['available' => $available, 'first_year' => null, 'renewal' => null, 'item_id' => null]);
})->with([
    'nom premium' => [['domain' => 'site.com', 'is_available' => true, 'is_premium' => true], [year_price('.COM', 899, 1599)], true],
    'deux devises' => [['domain' => 'site.com', 'is_available' => true], [year_price('.COM', 899, 1599), year_price('.COM', 999, 1699, 'USD')], true],
    'extension absente' => [['domain' => 'site.com', 'is_available' => true], [], true],
    'nom non vérifié' => [['domain' => 'autre.com', 'is_available' => true], [year_price('.COM', 899, 1599)], null],
]);

it('commande avec l’article, le paiement et le titulaire contrôlés', function () {
    hostinger([
        'billing/v1/payment-methods' => [['id' => 1, 'is_default' => false, 'is_expired' => false, 'is_suspended' => false], ['id' => 2, 'is_default' => true, 'is_expired' => false, 'is_suspended' => false]],
        'domains/v1/whois*' => [['id' => 8, 'is_default' => false], ['id' => 9, 'is_default' => true]],
        'domains/v1/portfolio' => Http::response(['status' => 'payment_initiated'], 202),
    ])->order('site.co.uk', ['item_id' => 'article'], true);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/whois?tld=co.uk'));
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->data() === ['domain' => 'site.co.uk', 'item_id' => 'article', 'payment_method_id' => 2, 'domain_contacts' => ['owner_id' => 9, 'admin_id' => 9, 'billing_id' => 9, 'tech_id' => 9]]);
});

it('n’envoie rien s’il manque de quoi commander', function (array $quote, array $card, array $whois, string $message) {
    $api = hostinger(['billing/v1/payment-methods' => [$card], 'domains/v1/whois*' => $whois]);
    $e = caught(fn () => $api->order('site.com', $quote, true));
    expect($e->sent)->toBeFalse()->and($e->transient())->toBeFalse()->and($e->getMessage())->toContain($message)->toContain('Aucune commande envoyée');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
})->with(function () {
    $card = ['id' => 2, 'is_default' => true, 'is_expired' => false, 'is_suspended' => false];

    return [
        'article' => [[], $card, [['id' => 9, 'is_default' => true]], 'article'],
        'carte expirée' => [['item_id' => 'a'], ['is_expired' => true] + $card, [['id' => 9, 'is_default' => true]], 'moyen de paiement'],
        'titulaire' => [['item_id' => 'a'], $card, [['id' => 9, 'is_default' => false]], 'profil WHOIS'],
    ];
});

it('suit une commande par la liste des domaines', function (string $status, string $expected) {
    expect(hostinger(['domains/v1/portfolio' => [['domain' => null, 'status' => 'pending_setup'], ['domain' => 'site.com', 'status' => $status]]])->orderStatus('site.com'))->toBe($expected);
})->with([['active', 'registered'], ['requested', 'pending'], ['pending_verification', 'pending'], ['deleted', 'absent']]);

it('ne repaie jamais un domaine payé mais pas enregistré', function (string $status) {
    $c = connect($this->ws, 'hostinger');
    $offer = as_user($this->user)->postJson('/domaines/devis', ['fqdn' => 'paye.test', 'buy' => true])->json('offers.0');
    $config = config_for('paye.test', ['mode' => 'buy', 'registrar_id' => $c->id, 'quote_id' => $offer['quote_id'], 'profile' => 'reserved']);
    Simulator::set(['registrar/paye.test' => ['expires' => now()->addYear()->toIso8601String(), 'autorenew' => true, 'ns' => ['ns1.dns-parking.com', 'ns2.dns-parking.com'], 'ds' => [], 'at' => 'hostinger', 'status' => $status]]);
    $op = launch($this->user, $config);
    expect($op->status)->toBe('failed')->and(step($op, 'purchase')->message)->toContain('Termine-le dans hPanel')->and(Simulator::state()['orders'])->toBe([]);
    expect((new Hostinger($c))->domains())->toBe([]);
})->with(['pending_setup', 'failed']);

it('remonte une panne au lieu de dire le domaine ou la zone absents', function () {
    $api = hostinger(['*' => Http::response([], 500)]);
    foreach ([fn () => $api->domain('site.com'), fn () => $api->findZone('site.com'), fn () => $api->orderStatus('site.com'), fn () => $api->dsRecords('site.com')] as $run) {
        expect(caught($run)->kind)->toBe('server');
    }
});

it('refuse un nombre de serveurs de noms hors limites', function () {
    expect(caught(fn () => hostinger([])->setNameservers('site.com', ['ns1.a.com']))->kind)->toBe('invalid');
    Http::assertNothingSent();
});

it('déduit l’absence de DS des clés publiées, et bloque dans le doute', function () {
    $answer = fn (?array $keys, ?bool $ok) => ['authoritative' => ['nameservers' => [['nameserver' => 'ns1.a.com', 'records' => $keys]]], 'vantage_points' => [['records' => null, 'is_propagated' => $ok]]];
    $api = hostinger(['dns/v1/propagation/site.com/DNSKEY' => Http::sequence([
        Http::response($answer(null, true)), Http::response($answer(['257 3 13 cle'], null)), Http::response($answer(null, null)), Http::response(['message' => 'busy'], 404),
    ])]);
    expect($api->dsRecords('site.com'))->toBe([])->and($api->dsRecords('site.com'))->toBe([['dnskey' => '257 3 13 cle']]);
    foreach ([1, 2] as $_) {
        expect(caught(fn () => $api->dsRecords('site.com'))->transient())->toBeTrue();
    }
});

it('désigne une entrée par sa valeur exacte et ne touche à aucune autre', function () {
    $api = hostinger(['dns/v1/zones/site.com*' => fn (Request $r) => Http::response($r->method() !== 'GET' ? ['message' => 'Request accepted'] : [
        ['name' => '@', 'type' => 'SOA', 'ttl' => 3600, 'records' => [['content' => 'ns1. dns. 1']]],
        ['name' => 'six', 'type' => 'AAAA', 'ttl' => 300, 'records' => [['content' => '2001:0db8::0001', 'is_disabled' => false], ['content' => '2001:db8::2', 'is_disabled' => true]]],
        ['name' => '@', 'type' => 'TXT', 'ttl' => 300, 'records' => [['content' => '"v=spf1 -all"']]],
    ])]);
    expect(array_map(fn (Record $r) => $r->key(), $api->records('site.com', 'site.com')))->toBe(['AAAA|six|2001:db8::1|', 'TXT|@|v=spf1 -all|']);
    $row = fn (string $type, string $name, string $content) => Record::make(['type' => $type, 'name' => $name, 'content' => $content, 'ttl' => 300])->toArray();

    $api->applyChange('site.com', 'site.com', ['op' => 'update', 'before' => $row('AAAA', 'six', '2001:db8::1'), 'after' => $row('AAAA', 'six', '2001:db8::9')]);
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['name' => 'six', 'type' => 'AAAA', 'content' => '2001:0db8::0001', 'new_content' => '2001:db8::9', 'ttl' => 300]);

    // Autre type : l'ancienne valeur part d'abord, désignée seule.
    $api->applyChange('site.com', 'site.com', ['op' => 'update', 'before' => $row('TXT', '@', 'v=spf1 -all'), 'after' => $row('A', '@', '192.0.2.1')]);
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->data() === ['filters' => [['name' => '@', 'type' => 'TXT', 'content' => '"v=spf1 -all"']]]);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->data() === ['name' => '@', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 300]);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');

    expect(caught(fn () => $api->applyChange('site.com', 'site.com', ['op' => 'delete', 'before' => $row('TXT', '@', 'absente'), 'after' => null]))->kind)->toBe('not_found');
});

it('ne passe la délégation à Cloudflare que si la zone ne publie aucune clé DNSSEC', function (array $keys, string $status) {
    connect($this->ws, 'cloudflare');
    $c = connect($this->ws, 'hostinger');
    Simulator::set(['registrar/bouge.test' => ['expires' => now()->addYear()->toIso8601String(), 'autorenew' => true, 'ns' => ['ns1.dns-parking.com', 'ns2.dns-parking.com'], 'ds' => $keys, 'at' => 'hostinger'], 'hostinger_zones/bouge.test' => []]);
    (new Hostinger($c))->applyChange('bouge.test', 'bouge.test', ['op' => 'create', 'before' => null, 'after' => Record::make(['type' => 'A', 'name' => '@', 'content' => '192.0.2.1'])->toArray()]);
    $op = launch($this->user, config_for('bouge.test', ['registrar_id' => $c->id, 'services' => ['cloudflare' => true]]));
    expect(step($op, 'zone_copy')->status)->toBe('succeeded')->and(step($op, 'nameservers')->status)->toBe($status)
        ->and(Simulator::log('#^PUT hostinger.*/nameservers$#'))->toHaveCount($keys === [] ? 1 : 0);
})->with(['sans clé' => [[], 'succeeded'], 'avec clé' => [['257 3 13 cle'], 'action_required']]);

it('signale une entrée retirée entre la lecture et l’écriture', function () {
    $api = new Hostinger(connect($this->ws, 'hostinger'));
    Simulator::set(['hostinger_zones/zone.test' => []]);
    $r = Record::make(['type' => 'A', 'name' => '@', 'content' => '192.0.2.1'])->toArray();
    $api->applyChange('zone.test', 'zone.test', ['op' => 'create', 'before' => null, 'after' => $r]);
    Simulator::fail('#^DELETE hostinger#', 404);
    expect(caught(fn () => $api->applyChange('zone.test', 'zone.test', ['op' => 'delete', 'before' => $r, 'after' => null]))->kind)->toBe('not_found');
});

it('bloque la délégation tant qu’une entrée n’a pas pu être recopiée', function () {
    connect($this->ws, 'cloudflare');
    $c = connect($this->ws, 'hostinger');
    Simulator::set(['registrar/alias.test' => ['expires' => now()->addYear()->toIso8601String(), 'autorenew' => true, 'ns' => ['ns1.dns-parking.com', 'ns2.dns-parking.com'], 'ds' => [], 'at' => 'hostinger'], 'hostinger_zones/alias.test' => []]);
    $api = new Hostinger($c);
    $api->applyChange('alias.test', 'alias.test', ['op' => 'create', 'before' => null, 'after' => Record::make(['type' => 'A', 'name' => 'blog', 'content' => '192.0.2.1'])->toArray()]);
    $zone = Simulator::state()['hostinger_zones']['alias.test'];
    Simulator::set(['hostinger_zones/alias.test' => [...$zone, ['type' => 'ALIAS', 'name' => '@', 'ttl' => 300, 'records' => [['content' => 'site.hstgr.net.', 'is_disabled' => false]]]]]);
    $op = launch($this->user, config_for('alias.test', ['registrar_id' => $c->id, 'services' => ['cloudflare' => true]]));
    expect(step($op, 'zone_copy'))->status->toBe('action_required')->message->toContain('ALIAS @')->and(step($op, 'nameservers')->status)->toBe('pending')
        ->and(Simulator::log('#^PUT hostinger.*/nameservers$#'))->toBe([]);
});
