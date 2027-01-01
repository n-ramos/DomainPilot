<?php

namespace App\Infrastructure\Connectors\Scaleway;

use App\Infrastructure\Demo\DemoApi;
use App\Infrastructure\Demo\Simulator;
use Psr\Http\Message\RequestInterface;

/** Formats relevés dans les échanges réels du fournisseur Terraform officiel. */
final class ScalewayDemo extends DemoApi
{
    public const ORDER = '#^POST scaleway\.sim\.test/domain/v2beta1/buy-domains$#';

    public function authorized(RequestInterface $r): bool
    {
        return $r->getHeaderLine('X-Auth-Token') === Simulator::TOKEN;
    }

    public function handle(string $m, string $p, array $q, array $b, RequestInterface $r): array
    {
        $p = (string) preg_replace('#^/domain/v2beta1#', '', $p);
        $doms = array_filter($this->s['registrar'], fn ($d) => $d['at'] === 'scaleway');
        $zones = ($this->s['scaleway_zones'] ?? []) + array_map(fn () => [], $doms);
        $zone = fn (string $f) => ['domain' => $f, 'subdomain' => '', 'ns' => array_map(fn ($n) => $n.'.', $doms[$f]['ns'] ?? ['ns0.dom.scw.cloud', 'ns1.dom.scw.cloud']), 'status' => 'active'];
        $summary = fn (string $f, array $d) => ['domain' => $f, 'auto_renew_status' => $d['autorenew'] ? 'enabled' : 'disabled', 'expired_at' => $d['expires'], 'registrar' => 'SCALEWAY', 'is_external' => false, 'status' => 'active'];
        $show = fn (string $f, array $d) => $summary($f, $d) + ['dns_zones' => [$zone($f)], 'dnssec' => ['status' => $d['ds'] === [] ? 'disabled' : 'enabled', 'ds_records' => $d['ds']], 'owner_contact' => ['whois_opt_in' => false]];
        if ($p === '/domains') {
            return [200, ['total_count' => count($doms), 'domains' => array_map($summary, array_keys($doms), $doms)]];
        }
        if ($p === '/dns-zones') {
            $names = array_values(array_filter(array_keys($zones), fn ($f) => ! isset($q['dns_zones']) || $q['dns_zones'] === $f));

            return [200, ['total_count' => count($names), 'dns_zones' => array_map($zone, $names)]];
        }
        if ($p === '/tasks') {
            return [200, ['total_count' => 0, 'tasks' => []]];
        }
        if ($p === '/search-domains') {
            $f = (string) $q['domains'];
            $offer = fn (float $v) => ['price' => ['currency_code' => 'EUR', 'units' => (int) $v, 'nanos' => (int) round(($v - (int) $v) * 1e9)]];

            return [200, ['available_domains' => [[
                'domain' => $f, 'available' => ! in_array($f, $this->s['taken'], true) && ! isset($this->s['registrar'][$f]),
                'tld' => ['duration_in_years_min' => 1, 'offers' => ['create' => $offer($this->s['prices']['first']), 'renew' => $offer($this->s['prices']['renewal'])]],
            ]]]];
        }
        if ($p === '/check-contacts-compatibility') {
            return [200, ['compatible' => true]];
        }
        if ($p === '/buy-domains') {
            $this->s['orders'][] = $b['domains'][0];
            $this->register($b['domains'][0], 'scaleway', ['ns0.dom.scw.cloud', 'ns1.dom.scw.cloud']);

            return [200, ['domains' => $b['domains'], 'project_id' => $b['project_id'], 'task_id' => $this->id('task-')]];
        }
        if (preg_match('#^/domains/([^/]+)(/enable-dnssec)?$#', $p, $x) && isset($doms[$x[1]])) {
            if (isset($x[2])) {
                $this->s['registrar'][$x[1]]['ds'][] = $b['ds_record'];
            }

            return [200, $show($x[1], $this->s['registrar'][$x[1]])];
        }
        if (preg_match('#^/dns-zones/([^/]+)/nameservers$#', $p, $x) && isset($doms[$x[1]])) {
            $this->s['registrar'][$x[1]]['ns'] = array_column($b['ns'], 'name');

            return [200, ['ns' => $b['ns']]];
        }
        if (preg_match('#^/dns-zones/([^/]+)/records$#', $p, $x) && isset($zones[$x[1]])) {
            $rows = $zones[$x[1]];
            if ($m === 'GET') {
                $rows = array_values(array_filter($rows, fn ($row) => ! isset($q['id']) || $row['id'] === $q['id']));

                return [200, ['total_count' => count($rows), 'records' => $rows]];
            }
            foreach ($b['changes'] as $change) {
                $op = (string) key($change);
                $id = $change[$op]['id'] ?? $this->id('rec-');
                unset($rows[$id]);
                foreach ($change[$op]['records'] ?? [] as $row) {
                    $rows[$id] = ['id' => $id, 'data' => self::rewrite($row['type'], $row['data'], $x[1])] + $row + ['priority' => 0];
                }
            }
            $this->s['scaleway_zones'][$x[1]] = $rows;

            return [200, ['records' => []]];
        }

        return [404, ['message' => 'domain not found']];
    }

    /** Ce que Scaleway garde : cible complétée par la zone sans point final, TXT entre guillemets où seuls les guillemets sont échappés. */
    private static function rewrite(string $type, string $data, string $zone): string
    {
        return match ($type) {
            'CNAME', 'NS', 'MX', 'SRV' => str_ends_with($data, '.') ? $data : "{$data}.{$zone}.",
            'TXT' => '"'.str_replace('"', '\\"', stripslashes(trim($data, '"'))).'"',
            default => $data,
        };
    }

    public static function emptyZone(string $fqdn): array
    {
        return ["scaleway_zones/{$fqdn}" => []];
    }
}
