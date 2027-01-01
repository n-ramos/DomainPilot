<?php

namespace App\Infrastructure\Connectors\Gandi;

use App\Infrastructure\Demo\DemoApi;
use Psr\Http\Message\RequestInterface;

final class GandiDemo extends DemoApi
{
    public const ORDER = '#^POST gandi\.sim\.test/v5/domain/domains$#';

    public function handle(string $m, string $p, array $q, array $b, RequestInterface $r): array
    {
        $p = (string) preg_replace('#^/v5#', '', $p);
        $doms = array_filter($this->s['registrar'], fn ($d) => $d['at'] === 'gandi');
        $show = fn (string $f, array $d) => ['fqdn' => $f, 'dates' => ['registry_ends_at' => $d['expires']], 'autorenew' => ['enabled' => $d['autorenew']], 'nameservers' => $d['ns'], 'contacts' => ['owner' => ['data_obfuscated' => true]]];
        if ($p === '/domain/check') {
            $f = (string) $q['name'];
            $status = str_starts_with($f, 'incertain') ? 'error_timeout' : (in_array($f, $this->s['taken'], true) || isset($this->s['registrar'][$f]) ? 'unavailable' : 'available');
            $price = fn (float $now, float $normal) => [['min_duration' => 1, 'duration_unit' => 'y', 'price_after_taxes' => $now, 'normal_price_after_taxes' => $normal]];

            return [200, ['currency' => 'EUR', 'products' => [
                ['process' => 'create', 'status' => $status, 'taxes' => [['rate' => 20]], 'prices' => $status === 'available' ? $price($this->s['prices']['first'], $this->s['prices']['renewal']) : []],
                ['process' => 'renew', 'status' => $status, 'prices' => $price($this->s['prices']['renewal'], $this->s['prices']['renewal'])],
            ]]];
        }
        if ($p === '/domain/domains' && $m === 'POST') {
            if ($r->hasHeader('Dry-Run')) {
                return [200, ['status' => 'success']];
            }
            $this->s['orders'][] = $b['fqdn'];
            $this->register($b['fqdn'], 'gandi', ['ns1.gandi.net', 'ns2.gandi.net', 'ns3.gandi.net']);
            $this->s['livedns'][$b['fqdn']] ??= [];

            return [202, ['message' => 'Created']];
        }
        if ($p === '/domain/domains') {
            return [200, array_map($show, array_keys($doms), $doms)];
        }
        if (preg_match('#^/domain/domains/([^/]+)(/\w+)?$#', $p, $x)) {
            if (! isset($doms[$x[1]])) {
                return [404, ['message' => 'Not found']];
            }
            $d = &$this->s['registrar'][$x[1]];
            switch ($x[2] ?? '') {
                case '/nameservers': $d['ns'] = $b['nameservers'];

                    return [202, []];
                case '/dnskeys':
                    if ($m === 'POST') {
                        $d['ds'][] = $b;

                        return [202, []];
                    }

                    return [200, $d['ds']];
                default: return [200, $show($x[1], $d)];
            }
        }
        if ($p === '/livedns/domains') {
            return [200, []];
        }
        if (preg_match('#^/livedns/domains/([^/]+)(?:/(records|nameservers))?(?:/([^/]+)/(\w+))?$#', $p, $x)) {
            if (! isset($this->s['livedns'][$x[1]])) {
                return [404, []];
            }
            $sets = &$this->s['livedns'][$x[1]];
            if (isset($x[3])) {
                $key = $x[3].'/'.$x[4];
                if ($m === 'PUT') {
                    $sets[$key] = ['rrset_name' => $x[3], 'rrset_type' => $x[4], 'rrset_ttl' => $b['rrset_ttl'], 'rrset_values' => $b['rrset_values']];
                } elseif ($m === 'DELETE') {
                    unset($sets[$key]);
                }

                return isset($sets[$key]) || $m !== 'GET' ? [200, $sets[$key] ?? []] : [404, []];
            }

            return [200, ($x[2] ?? '') === 'records' ? array_values($sets) : (($x[2] ?? '') === 'nameservers' ? ['ns1.gandi.net'] : ['fqdn' => $x[1]])];
        }

        return [404, []];
    }

    public static function emptyZone(string $fqdn): array
    {
        return ["livedns/{$fqdn}" => []];
    }
}
