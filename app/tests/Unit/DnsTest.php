<?php

use App\Domain\Dns\BindFile;
use App\Domain\Dns\Record;
use App\Domain\Dns\ZoneDiff;
use App\Domain\Dns\ZoneValidator;
use App\Domain\Fqdn;
use App\Infrastructure\Net\AddressGuard;

function rec(string $type, string $name, string $content, array $o = []): Record
{
    return Record::make(compact('type', 'name', 'content') + $o, 'exemple.test');
}

it('normalise les domaines internationalisés', function () {
    expect(Fqdn::parse(' Éléphant.FR. ')->ascii)->toBe('xn--lphant-9uab.fr')
        ->and(Fqdn::parse('xn--lphant-9uab.fr')->unicode)->toBe('éléphant.fr')
        ->and(Fqdn::parse('exemple.co.uk')->ascii)->toBe('exemple.co.uk');
});

it('refuse les noms invalides', fn (string $v) => expect(Fqdn::tryParse($v))->toBeNull())->with(['', 'localhost', '-a.fr', 'a..fr', 'http://a.fr', 'a b.fr', '10.0.0.1', 'a.fr/x', str_repeat('a', 64).'.fr']);

it('ne double jamais le suffixe de zone', function () {
    expect(Record::relative('www.exemple.test.', 'exemple.test'))->toBe('www')
        ->and(Record::relative('exemple.test', 'exemple.test'))->toBe('@')
        ->and(rec('A', 'www.exemple.test', '1.1.1.1')->absolute('exemple.test'))->toBe('www.exemple.test');
});

it('détecte les erreurs de zone', function (array $records, string $code) {
    expect(array_column(ZoneValidator::check(array_map(fn ($r) => rec(...$r), $records)), 'code'))->toContain($code);
})->with([
    'doublon' => [[['A', '@', '1.1.1.1'], ['A', '@', '1.1.1.1']], 'duplicate'],
    'cname en conflit' => [[['CNAME', 'www', 'a.test'], ['TXT', 'www', 'x']], 'cname_conflict'],
    'spf multiple' => [[['TXT', '@', 'v=spf1 -all'], ['TXT', '@', 'v=spf1 ~all']], 'multiple_spf'],
    'dmarc multiple' => [[['TXT', '_dmarc', 'v=DMARC1; p=none'], ['TXT', '_dmarc', 'v=DMARC1; p=reject']], 'multiple_dmarc'],
    'adresse invalide' => [[['A', '@', '1.1.1']], 'content'],
]);

it('refuse les valeurs invalides', fn (Record $r, string $field) => expect(array_column(ZoneValidator::recordErrors($r), 0))->toContain($field))->with([
    [fn () => rec('A', '@', '999.1.1.1'), 'content'], [fn () => rec('AAAA', '@', '1.1.1.1'), 'content'], [fn () => rec('MX', '@', '1.1.1.1', ['priority' => 10]), 'content'],
    [fn () => rec('MX', '@', 'mx.test'), 'priority'], [fn () => rec('SRV', '_sip._tcp', '5 x cible.test', ['priority' => 1]), 'content'], [fn () => rec('CAA', '@', 'letsencrypt.org'), 'content'],
    [fn () => rec('CNAME', 'send', 'x.test', ['proxied' => true]), 'proxied'], [fn () => rec('MX', '@', 'mx.test', ['priority' => 1, 'proxied' => true]), 'proxied'], [fn () => rec('A', '@', '1.1.1.1', ['ttl' => 5]), 'ttl'],
]);

it('accepte tous les types pris en charge', fn (Record $r) => expect(ZoneValidator::recordErrors($r))->toBe([]))->with([
    [fn () => rec('A', '*', '1.1.1.1')], [fn () => rec('AAAA', '@', '2606:4700::1111')], [fn () => rec('CNAME', 'www', 'exemple.test')], [fn () => rec('MX', '@', '.', ['priority' => 0])],
    [fn () => rec('SRV', '_sip._tcp', '5 5060 sip.exemple.test', ['priority' => 1])], [fn () => rec('CAA', '@', '0 issue "letsencrypt.org"')], [fn () => rec('NS', 'sub', 'ns1.exemple.test')], [fn () => rec('TXT', '_dmarc', 'v=DMARC1; p=none')],
]);

it('conserve la zone par aller-retour BIND, y compris les TXT longs et multiples', function () {
    $long = 'v=DKIM1; p='.str_repeat('Ab"\\', 120);
    $zone = [rec('A', '@', '1.1.1.1'), rec('MX', '@', 'mx1.mail.test', ['priority' => 10, 'ttl' => 3600]), rec('TXT', 'k1._domainkey', $long), rec('TXT', '@', 'un'), rec('TXT', '@', 'deux; trois'),
        rec('SRV', '_sip._tcp', '5 5060 sip.exemple.test', ['priority' => 1]), rec('CAA', '@', '0 issue "letsencrypt.org"'), rec('CNAME', '*', 'exemple.test')];
    $back = BindFile::import(BindFile::export($zone, 'exemple.test'), 'exemple.test')['records'];
    $keys = fn (array $z) => collect($z)->map(fn ($r) => $r->key())->sort()->values()->all();
    expect($keys($back))->toBe($keys($zone));
});

it('rapproche les modifications et applique le diff à l’identique', function () {
    $from = [rec('A', '@', '1.1.1.1'), rec('TXT', '@', 'a'), rec('TXT', '@', 'b')];
    $to = [rec('A', '@', '1.0.0.1'), rec('TXT', '@', 'b'), rec('TXT', '@', 'a'), rec('CNAME', 'www', 'exemple.test')];
    $diff = ZoneDiff::between($from, $to);
    expect(array_column($diff, 'op'))->toBe(['update', 'create'])
        ->and(ZoneDiff::hash(ZoneDiff::apply($from, $diff)))->toBe(ZoneDiff::hash($to));
});

it('bloque les adresses non publiques', fn (string $ip) => expect(AddressGuard::isPublic($ip))->toBeFalse())->with(['127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '198.18.0.1', '::1', 'fe80::1', 'fd00::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::']);
it('accepte les adresses publiques', fn (string $ip) => expect(AddressGuard::isPublic($ip))->toBeTrue())->with(['1.1.1.1', '2606:4700:4700::1111']);

it('refuse un type, un nom ou une valeur inutilisables', fn (Record $r, string $field) => expect(array_column(ZoneValidator::recordErrors($r), 0))->toContain($field))->with([
    'type inconnu' => [fn () => rec('HINFO', '@', 'x'), 'type'], 'nom' => [fn () => rec('A', 'a b', '1.1.1.1'), 'name'],
    'valeur vide' => [fn () => rec('TXT', '@', ''), 'content'], 'nom SRV' => [fn () => rec('SRV', 'sip', '5 443 cible.test', ['priority' => 1]), 'name'],
]);

it('lit un fichier de zone sur plusieurs lignes et rend compte de ce qu’il laisse', function () {
    $zone = "@ IN SOA ns.exemple.test. admin.exemple.test. (\n  1 ; numéro\n  3600 )\nlong IN TXT ( \"début \"\n  \"fin\" )\n@ IN HINFO pc linux\nillisible\n";
    ['records' => $records, 'skipped' => $skipped] = BindFile::import($zone, 'exemple.test');
    expect($records)->toHaveCount(1)->and($records[0]->content)->toBe('début fin')->and($skipped)->toHaveCount(3)->and($skipped[2])->toBe('illisible');
});
