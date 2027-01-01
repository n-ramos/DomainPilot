<?php

namespace App\Infrastructure\Connectors\Infomaniak;

use App\Infrastructure\Demo\DemoApi;
use Psr\Http\Message\RequestInterface;

final class InfomaniakDemo extends DemoApi
{
    public const ORDER = '#^POST infomaniak\.sim\.test/2/domains/accounts/42/create$#';

    public function handle(string $m, string $p, array $q, array $b, RequestInterface $r): array
    {
        $ok = fn (mixed $d) => [200, ['result' => 'success', 'data' => $d]];
        $doms = array_filter($this->s['registrar'], fn ($d) => $d['at'] === 'infomaniak');
        $show = fn (string $f, array $d) => ['name' => $f, 'expires_at' => strtotime($d['expires']), 'nameservers' => ['nameservers' => $d['ns']], 'options' => ['domain_privacy' => true, 'dnssec' => $d['ds'] !== []]];
        if ($p === '/1/accounts') {
            return $ok([['id' => 42]]);
        }
        if ($p === '/2/domains/domains') {
            return $ok(array_map($show, array_keys($doms), $doms));
        }
        if (str_ends_with($p, '/check')) {
            $f = $b['domain'];

            return $ok(['is_available' => ! in_array($f, $this->s['taken'], true) && ! isset($this->s['registrar'][$f]), 'is_premium' => false, 'action' => ['pricing' => ['currency' => 'EUR', 'registration_period_prices' => [['period' => 1, 'amount_excl_tax' => 9.5]]]]]);
        }
        if (str_ends_with($p, '/create')) {
            $this->s['orders'][] = $b['domain'];
            $this->register($b['domain'], 'infomaniak', ['ns11.infomaniak.ch', 'ns12.infomaniak.ch']);
            $this->s['infomaniak_zones'][$b['domain']] ??= [];

            return $ok(true);
        }
        if (preg_match('#^/2/domains/domains/([^/]+)(/nameservers)?$#', $p, $x)) {
            if (! isset($doms[$x[1]])) {
                return [404, ['result' => 'error']];
            }
            if ($m === 'PUT') {
                $this->s['registrar'][$x[1]]['ns'] = $b['nameservers'];
            }

            return $ok($show($x[1], $doms[$x[1]]));
        }
        // Format relevé le 31/12/2026 : https://developer.infomaniak.com/docs/api/get/2/zones/%7Bzone%7D/records
        if (preg_match('#^/2/zones/([^/]+)(/records)?(?:/(\w+))?$#', $p, $x) && isset($this->s['infomaniak_zones'][$x[1]])) {
            $rows = &$this->s['infomaniak_zones'][$x[1]];
            if (! isset($x[2])) {
                return $ok(['id' => 1, 'fqdn' => $x[1], 'dnssec' => ['is_enabled' => false], 'nameservers' => ['ns11.infomaniak.ch', 'ns12.infomaniak.ch']]);
            }
            if ($m === 'GET') {
                return $ok(array_values($rows));
            }
            if (isset($b['ttl']) && ($b['ttl'] < 60 || $b['ttl'] > 86400)) {
                return [422, ['result' => 'error', 'error' => ['description' => 'Validation failed']]];
            }
            if ($m === 'POST') {
                $id = $this->id('');
                $rows[$id] = ['id' => (int) $id, 'source' => $b['source'] ?? '.', 'type' => $b['type'], 'ttl' => $b['ttl'], 'target' => $b['target'], 'updated_at' => time()];

                return [201, $ok($rows[$id])[1]];
            }
            $id = str_pad($x[3] ?? '', 6, '0', STR_PAD_LEFT);
            if (! isset($rows[$id])) {
                return [404, ['result' => 'error']];
            }
            if ($m === 'DELETE') {
                unset($rows[$id]);

                return $ok(true);
            }
            $rows[$id] = array_intersect_key($b, ['target' => 1, 'ttl' => 1]) + $rows[$id];

            return $ok($rows[$id]);
        }

        return [404, ['result' => 'error']];
    }

    public static function emptyZone(string $fqdn): array
    {
        return ["infomaniak_zones/{$fqdn}" => []];
    }
}
