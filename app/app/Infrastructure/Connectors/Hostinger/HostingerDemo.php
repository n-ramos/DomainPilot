<?php

namespace App\Infrastructure\Connectors\Hostinger;

use App\Domain\Dns\BindFile;
use App\Infrastructure\Demo\DemoApi;
use Psr\Http\Message\RequestInterface;

final class HostingerDemo extends DemoApi
{
    public const ORDER = '#^POST hostinger\.sim\.test/api/domains/v1/portfolio$#';

    public function handle(string $m, string $p, array $q, array $b, RequestInterface $r): array
    {
        $ok = [200, ['message' => 'Request accepted']];
        $missing = [404, ['message' => 'Not found', 'correlation_id' => 'demo']];
        $mine = array_filter($this->s['registrar'], fn ($d) => $d['at'] === 'hostinger');
        switch ($p) {
            case '/api/domains/v1/portfolio':
                if ($m === 'POST') {
                    $this->s['orders'][] = $b['domain'];
                    $this->register($b['domain'], 'hostinger', ['ns1.dns-parking.com', 'ns2.dns-parking.com']);
                    $this->s['hostinger_zones'][$b['domain']] ??= [];

                    return [200, ['id' => 2957086, 'status' => 'completed', 'currency' => 'EUR', 'subtotal' => 899, 'total' => 1079]];
                }

                return [200, [
                    ['id' => 1, 'domain' => null, 'type' => 'free_domain', 'status' => 'pending_setup', 'expires_at' => null],
                    ...array_map(fn ($f, $d) => ['id' => 2, 'domain' => $f, 'type' => 'domain', 'status' => $d['status'] ?? 'active', 'expires_at' => $d['expires']], array_keys($mine), $mine),
                ]];
            case '/api/domains/v1/availability':
                $f = $b['domain'].'.'.$b['tlds'][0];

                return [200, [['domain' => $f, 'is_available' => ! isset($this->s['registrar'][$f]) && ! in_array($f, $this->s['taken'], true), 'is_alternative' => false, 'is_premium' => false, 'restriction' => null]]];
            case '/api/billing/v1/catalog':
                $name = rtrim($q['name'], '*');
                $item = fn (string $name, int $first) => ['id' => 'demo', 'name' => $name, 'category' => 'DOMAIN', 'prices' => array_map(fn (int $years) => ['id' => 'hostingercom-domain'.strtolower(strtr($name, '.', '-'))."-eur-{$years}y", 'currency' => 'EUR', 'price' => 1399 * $years, 'first_period_price' => $first * $years, 'period' => $years, 'period_unit' => 'year'], [1, 2])];

                return [200, [$item($name.'ING', 100), $item($name, 899)]];
            case '/api/billing/v1/payment-methods': return [200, [['id' => 6523, 'is_default' => true, 'is_expired' => false, 'is_suspended' => false]]];
            case '/api/domains/v1/whois': return [200, [['id' => 746263, 'tld' => $q['tld'], 'is_default' => true]]];
        }
        if (preg_match('#^/api/domains/v1/portfolio/([^/]+)(/nameservers)?$#', $p, $x) && isset($mine[$x[1]])) {
            if (isset($x[2])) {
                $this->s['registrar'][$x[1]]['ns'] = array_values($b);

                return $ok;
            }

            return [200, ['domain' => $x[1], 'status' => 'active', 'is_privacy_protected' => true, 'name_servers' => array_combine(array_map(fn ($i) => 'ns'.($i + 1), array_keys($mine[$x[1]]['ns'])), $mine[$x[1]]['ns']), 'expires_at' => $mine[$x[1]]['expires']]];
        }
        if (preg_match('#^/api/dns/v1/propagation/([^/]+)/DNSKEY$#', $p, $x) && isset($mine[$x[1]])) {
            $keys = $mine[$x[1]]['ds'] ?: null;

            return [200, ['authoritative' => ['zone' => $x[1], 'nameservers' => [['nameserver' => 'ns1.dns-parking.com', 'records' => $keys]]], 'vantage_points' => [['records' => $keys, 'is_propagated' => true]]]];
        }
        if (preg_match('#^/api/dns/v1/zones/([^/]+)(/records)?$#', $p, $x) && isset($this->s['hostinger_zones'][$x[1]])) {
            if ($m === 'GET') {
                return [200, array_values($this->s['hostinger_zones'][$x[1]])];
            }
            $this->write($m, $b, $this->s['hostinger_zones'][$x[1]]);

            return $ok;
        }

        return $missing;
    }

    /** @param array<string, mixed> $b @param array<string, mixed> $sets */
    private function write(string $m, array $b, array &$sets): void
    {
        $f = $b['filters'][0] ?? $b;
        $key = $f['name'].'/'.$f['type'];
        // Comme l'API, les TXT ressortent entre guillemets.
        $show = fn (string $v) => ['content' => $f['type'] === 'TXT' ? BindFile::quote($v) : $v, 'is_disabled' => false];
        $set = $sets[$key] ?? ['name' => $f['name'], 'type' => $f['type'], 'ttl' => 14400, 'records' => []];
        $i = (int) array_search($f['content'], array_column($set['records'], 'content'), true);
        if ($m === 'POST') {
            $set['records'][] = $show($f['content']);
        } elseif ($m === 'PATCH') {
            $set['records'][$i] = $show($f['new_content']);
        } else {
            array_splice($set['records'], $i, 1);
        }
        $sets[$key] = ['ttl' => $f['ttl'] ?? $set['ttl']] + $set;
        if ($set['records'] === []) {
            unset($sets[$key]);
        }
    }

    public static function emptyZone(string $fqdn): array
    {
        return ["hostinger_zones/{$fqdn}" => []];
    }
}
