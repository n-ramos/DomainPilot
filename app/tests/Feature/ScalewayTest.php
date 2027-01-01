<?php

use App\Domain\Dns\Record;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Scaleway\Scaleway;
use App\Models\Connection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Formats propres à Scaleway, d'après les échanges réels enregistrés par le fournisseur Terraform officiel.
 * Le reste est couvert par ConnectorContractTest.
 */
const SCW = 'https://api.scaleway.com/domain/v2beta1';

/** @param array<string, mixed>|null $owner */
function scaleway(?array $owner = ['type' => 'individual', 'given' => 'Ada', 'family' => 'B', 'email' => 'a@b.test', 'phone' => '+33.612345678', 'streetaddr' => '1 rue', 'zip' => '59000', 'city' => 'Lille', 'country' => 'FR']): Scaleway
{
    return new Scaleway(new Connection(['provider' => 'scaleway', 'credentials' => ['token' => 'cle-secrete', 'owner' => $owner], 'meta' => ['project_id' => 'projet-1']]));
}

/** @return list<array<string, mixed>> */
function scw_sent(string $method, string $path): array
{
    return Http::recorded(fn (Request $r) => $r->method() === $method && str_starts_with($r->url(), SCW.$path))->map(fn ($pair) => $pair[0]->data())->values()->all();
}

/** @param array<string, mixed> $o @return array<string, mixed> */
function scw_row(string $type, string $data, array $o = []): array
{
    return $o + ['id' => 'r1', 'name' => '', 'type' => $type, 'data' => $data, 'ttl' => 3600, 'priority' => 0, 'comment' => null];
}

it('s’authentifie par X-Auth-Token et lit toutes les pages', function () {
    Http::fake([
        SCW.'/domains?*page=1&*' => Http::response(['total_count' => 2, 'domains' => [['domain' => 'un.fr', 'expired_at' => '2027-06-23T10:49:33Z', 'auto_renew_status' => 'disabled']]]),
        SCW.'/domains?*page=2&*' => Http::response(['total_count' => 2, 'domains' => [['domain' => 'deux.fr', 'expired_at' => null, 'auto_renew_status' => 'feature_status_unknown']]]),
        SCW.'/dns-zones?*' => Http::response(['total_count' => 2, 'dns_zones' => [['domain' => 'un.fr', 'subdomain' => 'app', 'ns' => ['ns1.ailleurs.test.']], ['domain' => 'un.fr', 'subdomain' => '', 'ns' => ['ns0.dom.scw.cloud.', 'ns1.dom.scw.cloud.']]]]),
    ]);
    expect(scaleway()->domains())->toBe([
        ['fqdn' => 'un.fr', 'expires_at' => '2027-06-23T10:49:33Z', 'auto_renew' => false, 'nameservers' => ['ns0.dom.scw.cloud', 'ns1.dom.scw.cloud'], 'privacy' => null],
        ['fqdn' => 'deux.fr', 'expires_at' => null, 'auto_renew' => null, 'nameservers' => [], 'privacy' => null],
    ]);
    Http::assertSent(fn (Request $r) => $r->hasHeader('X-Auth-Token', 'cle-secrete') && ! $r->hasHeader('Authorization'));
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'is_external=false'));
});

it('ne prend pas un domaine externe pour un domaine du compte, ni une panne pour une absence', function () {
    Http::fake([
        SCW.'/domains/externe.fr' => Http::response(['domain' => 'externe.fr', 'is_external' => true, 'status' => 'active']),
        SCW.'/domains/panne.fr' => Http::response([], 503),
    ]);
    expect(scaleway()->domain('externe.fr'))->toBeNull();
    expect(fn () => scaleway()->domain('panne.fr'))->toThrow(ApiException::class);
});

it('n’annonce pas la commande sans titulaire et explique un refus', function () {
    Http::fake([
        SCW.'/domains?*' => Http::response(['total_count' => 0, 'domains' => []]),
        SCW.'/dns-zones?*' => Http::response(['type' => 'permissions_denied', 'message' => 'insufficient permissions'], 403),
        SCW.'/search-domains?*' => Http::response(['type' => 'invalid_arguments', 'message' => 'invalid argument(s)', 'details' => [['argument_name' => 'domains', 'help_message' => 'nom refusé', 'reason' => 'constraint']]], 400),
    ]);
    $can = scaleway(null)->test();
    expect($can['purchase']['available'])->toBeFalse()->and($can['dns']['available'])->toBeFalse()->and($can['domains']['available'])->toBeTrue();
    expect(fn () => scaleway(null)->order('a.fr', [], true))->toThrow(ApiException::class, 'aucun titulaire');
    expect(fn () => scaleway()->check('a.fr'))->toThrow(ApiException::class, 'nom refusé');
});

it('lit le prix en units et nanos, sans rien inventer', function () {
    $offers = ['create' => ['price' => ['currency_code' => 'EUR', 'units' => 12, 'nanos' => 340000000]], 'renew' => ['price' => ['currency_code' => 'EUR', 'units' => 0, 'nanos' => 0]]];
    $tld = fn (?array $tld) => Http::response(['available_domains' => [['domain' => 'autre.fr', 'available' => false, 'tld' => null], ['domain' => 'a.fr', 'available' => true, 'tld' => $tld]]]);
    Http::fake([SCW.'/search-domains?*' => Http::sequence([
        $tld(['duration_in_years_min' => 1, 'offers' => $offers]), $tld(['duration_in_years_min' => 2, 'offers' => $offers]), $tld(null), Http::response(['available_domains' => []]),
    ])]);
    expect(scaleway()->check('a.fr'))->toMatchArray(['available' => true, 'first_year' => 12.34, 'renewal' => null, 'currency' => 'EUR', 'taxes_included' => false]);
    expect(scaleway()->check('a.fr'))->toMatchArray(['available' => true, 'first_year' => null, 'note' => 'Extension vendue pour plusieurs années : à commander chez Scaleway.']);
    expect(scaleway()->check('a.fr'))->toMatchArray(['available' => true, 'first_year' => null]);
    expect(scaleway()->check('a.fr'))->toMatchArray(['available' => null, 'first_year' => null]);
});

it('contrôle le titulaire puis commande une seule fois', function () {
    Http::fake([SCW.'/check-contacts-compatibility' => Http::response(['compatible' => true]), SCW.'/buy-domains' => Http::response(['task_id' => 't1'])]);
    scaleway()->order('a.fr', [], true);
    scaleway(['type' => 'company', 'given' => 'Ada', 'family' => 'B', 'orgname' => 'Société'])->order('b.fr', [], false);
    [$person, $company] = scw_sent('POST', '/buy-domains');
    expect($person)->toMatchArray(['domains' => ['a.fr'], 'duration_in_years' => 1, 'project_id' => 'projet-1'])
        ->and($person['owner_contact'])->toMatchArray(['legal_form' => 'individual', 'phone_number' => '+33.612345678', 'country' => 'FR', 'whois_opt_in' => false, 'extension_fr' => ['mode' => 'individual', 'individual_info' => ['whois_opt_in' => false]]])
        ->and($company['owner_contact'])->toMatchArray(['legal_form' => 'corporate', 'company_name' => 'Société', 'whois_opt_in' => true])->not->toHaveKey('extension_fr');
});

it('ne commande pas avec un titulaire refusé', function () {
    Http::fake([SCW.'/check-contacts-compatibility' => Http::sequence()->push(['compatible' => false, 'owner_check_result' => ['compatible' => false, 'error_message' => 'SIREN manquant']])->push(['message' => 'non'], 403)]);
    expect(fn () => scaleway()->order('a.fr', [], true))->toThrow(ApiException::class, 'SIREN manquant');
    expect(fn () => scaleway()->order('a.fr', [], true))->toThrow(ApiException::class, 'droits insuffisants');
    expect(scw_sent('POST', '/buy-domains'))->toBe([]);
});

it('suit la commande par sa tâche la plus récente', function (?string $domain, array $tasks, string $expected) {
    $tasks = array_map(fn (array $t) => $t + ['type' => 'create_domain', 'domain' => 'a.fr'], $tasks);
    Http::fake([
        SCW.'/domains/a.fr' => $domain ? Http::response(['domain' => 'a.fr', 'is_external' => false, 'status' => $domain]) : Http::response(['message' => 'domain not found'], 404),
        SCW.'/tasks?*' => Http::response(['total_count' => count($tasks), 'tasks' => $tasks]),
    ]);
    expect(scaleway()->orderStatus('a.fr'))->toBe($expected);
})->with([
    'fiche active' => ['active', [], 'registered'],
    'paiement en attente' => [null, [['status' => 'waiting_payment', 'started_at' => '2027-01-01T10:00:00Z']], 'pending'],
    'nouvelle commande après un ancien échec' => [null, [['status' => 'error', 'started_at' => '2026-01-01T10:00:00Z'], ['status' => 'new', 'started_at' => '2027-01-01T10:00:00Z', 'domain' => 'a.fr,b.fr']], 'pending'],
    'échec' => [null, [['status' => 'error', 'started_at' => '2027-01-01T10:00:00Z']], 'failed'],
    'création en erreur sans tâche' => ['create_error', [], 'failed'],
    'création en cours sans tâche' => ['creating', [], 'pending'],
    'autre domaine ou autre tâche' => [null, [['status' => 'new', 'started_at' => '2027-01-01T10:00:00Z', 'domain' => 'aa.fr'], ['status' => 'pending', 'started_at' => '2027-01-01T10:00:00Z', 'type' => 'update_domain']], 'absent'],
    'réussie mais pas encore visible' => [null, [['status' => 'success', 'started_at' => '2027-01-01T10:00:00Z']], 'absent'],
]);

it('publie un DS avec son identifiant calculé, sans remplacer une autre clé', function () {
    // Clé de la racine du DNS, d'identifiant public 20326.
    $root = 'AwEAAaz/tAm8yTn4Mfeh5eyI96WSVexTBAvkMgJzkKTOiW1vkIbzxeF3+/4RgWOq7HrxRixHlFlExOLAJr5emLvN7SWXgnLh4+B5xQlNVz8Og8kvArMtNROxVQuCaSnIDdD5LKyWbRd2n9WGe2R8PzgCmr3EgVLrjyBxWezF0jLHwVN8efS3rCj/EWgvIWgb9tarpVUDK/b58Da+sqqls3eNbuv7pr+eoZG+SrDK6nWeL3c6H5Apxz7LjVc1uTIdsIXxuOLYA4/ilBmSVIzuDWfdRUfhHdY6+cn8HFRm+2hM8AnXGXws9555KrUB5qihylGa8subX2Nn6UwNR1AkUTV74bU=';
    $key = ['algorithm' => 8, 'public_key' => $root, 'flags' => 257];
    $state = fn (string $status, array $ds) => Http::response(['domain' => 'a.fr', 'dnssec' => ['status' => $status, 'ds_records' => $ds]]);
    $published = ['key_id' => 20326, 'algorithm' => 'rsasha256', 'digest' => ['type' => 'sha_256', 'digest' => 'ab', 'public_key' => null]];
    Http::fake([
        SCW.'/domains/a.fr/enable-dnssec' => Http::response([]),
        SCW.'/domains/a.fr' => Http::sequence([$state('disabled', []), $state('enabled', [$published]), $state('enabled', [['key_id' => 1] + $published]), $state('enabled', [])]),
    ]);
    scaleway()->addDs('a.fr', $key);
    scaleway()->addDs('a.fr', $key); // déjà là : rien à envoyer
    expect(fn () => scaleway()->addDs('a.fr', $key))->toThrow(ApiException::class, 'autre clé');
    expect(scaleway()->dsRecords('a.fr'))->toHaveCount(1);
    expect(fn () => scaleway()->addDs('a.fr', ['algorithm' => 5] + $key))->toThrow(ApiException::class, 'algorithme');
    expect(scw_sent('POST', '/domains/a.fr/enable-dnssec'))->toBe([['ds_record' => ['key_id' => 20326, 'algorithm' => 'rsasha256', 'public_key' => ['key' => $root]]]]);
});

it('lit les entrées au format de Scaleway', function () {
    Http::fake([SCW.'/dns-zones/a.fr/records?*' => Http::response(['total_count' => 8, 'records' => [
        scw_row('NS', 'ns0.dom.scw.cloud.'), scw_row('MX', '1 aspmx.l.google.com.', ['priority' => 1]), scw_row('SRV', '100 1 3128 bigbox.example.com.', ['name' => '_p._tcp', 'priority' => 100]),
        scw_row('TXT', '"v=spf1 -all"', ['comment' => 'courriel']), scw_row('TXT', '"a \"b\" c\d"'), scw_row('TXT', '"un" "deux"'), scw_row('CAA', '0 issue letsencrypt.org'), scw_row('ALIAS', 'x.test.'),
    ]])]);
    $records = scaleway()->records('a.fr', 'a.fr');
    expect(array_map(fn (Record $r) => $r->key(), $records))->toBe([
        'NS|@|ns0.dom.scw.cloud|', 'MX|@|aspmx.l.google.com|1', 'SRV|_p._tcp|1 3128 bigbox.example.com|100', 'TXT|@|v=spf1 -all|', 'TXT|@|a "b" c\d|', 'TXT|@|undeux|', 'CAA|@|0 issue "letsencrypt.org"|',
    ])->and($records[3]->comment)->toBe('courriel')->and($records[3]->remoteId)->toBe('r1');
});

it('n’écrit que l’entrée visée, par son identifiant', function () {
    Http::fake([SCW.'/dns-zones/a.fr/records*' => fn (Request $r) => Http::response(['total_count' => 1, 'records' => [scw_row('MX', '10 mx.a.fr.')]])]);
    $before = Record::make(['type' => 'MX', 'name' => '@', 'content' => 'mx.a.fr', 'priority' => 10, 'remote_id' => 'r1'])->toArray();
    $txt = Record::make(['type' => 'TXT', 'name' => '@', 'content' => 'a "b" \c'])->toArray();
    $api = scaleway();
    $api->applyChange('a.fr', 'a.fr', ['op' => 'create', 'before' => null, 'after' => $txt]);
    $api->applyChange('a.fr', 'a.fr', ['op' => 'update', 'before' => $before, 'after' => ['priority' => 0, 'content' => '.', 'ttl' => 60] + $before]);
    $api->applyChange('a.fr', 'a.fr', ['op' => 'delete', 'before' => $before, 'after' => null]);
    $sent = scw_sent('PATCH', '/dns-zones/a.fr/records');
    expect(array_column($sent, 'changes'))->toBe([
        [['add' => ['records' => [['name' => '', 'type' => 'TXT', 'data' => '"a \"b\" \\\\c"', 'ttl' => 3600, 'comment' => null]]]]],
        [['set' => ['id' => 'r1', 'records' => [['name' => '', 'type' => 'MX', 'data' => '0 .', 'ttl' => 60, 'comment' => null]]]]],
        [['delete' => ['id' => 'r1']]],
    ])->and(array_unique(array_column($sent, 'disallow_new_zone_creation')))->toBe([true]);
});

it('refuse de toucher une entrée dynamique ou disparue', function (array $rows, ?string $id, string $message) {
    Http::fake([SCW.'/dns-zones/a.fr/records*' => Http::response(['total_count' => count($rows), 'records' => $rows])]);
    $before = Record::make(['type' => 'A', 'name' => '@', 'content' => '192.0.2.1', 'remote_id' => $id])->toArray();
    expect(fn () => scaleway()->applyChange('a.fr', 'a.fr', ['op' => 'delete', 'before' => $before, 'after' => null]))->toThrow(ApiException::class, $message);
    expect(scw_sent('PATCH', '/dns-zones'))->toBe([]);
})->with([
    'dynamique' => [[scw_row('A', '192.0.2.1', ['geo_ip_config' => ['default' => '192.0.2.1', 'matches' => []]])], 'r1', 'selon le visiteur'],
    'disparue' => [[], 'r1', 'introuvable'],
    'sans identifiant' => [[scw_row('A', '192.0.2.1')], null, 'introuvable'],
]);
