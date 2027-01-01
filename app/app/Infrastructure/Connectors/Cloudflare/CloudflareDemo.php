<?php

namespace App\Infrastructure\Connectors\Cloudflare;

use App\Infrastructure\Demo\DemoApi;
use App\Infrastructure\Demo\Simulator;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;

final class CloudflareDemo extends DemoApi
{
    public function handle(string $m, string $p, array $q, array $b, RequestInterface $r): array
    {
        $ok = fn (mixed $r) => [200, ['success' => true, 'result' => $r, 'result_info' => ['total_pages' => 1]]];
        $p = (string) preg_replace('#^/client/v4#', '', $p);
        $brief = fn (array $z) => ['id' => $z['id'], 'name' => $z['name'], 'status' => $z['status'], 'name_servers' => $z['ns'], 'account' => ['id' => 'acc1'], 'plan' => ['name' => 'Free Website']];
        if ($p === '/zones' && $m === 'POST') {
            $id = $this->id('zone');
            $this->s['zones'][$id] = Simulator::zone($id, $b['name']);

            return $ok($brief($this->s['zones'][$id]));
        }
        if ($p === '/zones') {
            foreach (array_keys($this->s['zones']) as $id) {
                $this->activate($id);
            }

            return $ok(array_values(array_map($brief, array_filter($this->s['zones'], fn ($z) => ! isset($q['name']) || $z['name'] === $q['name']))));
        }
        if ($p === '/accounts') {
            return $ok([['id' => 'acc1']]);
        }
        if ($p === '/graphql') {
            return [200, ['data' => ['viewer' => ['zones' => [['httpRequests1dGroups' => array_map(fn ($d) => ['dimensions' => ['date' => now()->subDays($d)->toDateString()], 'sum' => ['requests' => 1200 + $d * 137 % 500, 'cachedRequests' => 700 + $d * 91 % 300, 'threats' => $d * 7 % 11]], range(6, 0))]]]]]];
        }
        if (preg_match('#^/accounts/acc1/challenges/widgets(?:/([^/]+))?(/rotate_secret)?$#', $p, $x)) {
            $key = $x[1] ?? null;
            if ($m === 'POST' && ! $key) {
                $key = $this->id('0x4AAAAAAA');
                $this->s['widgets'][$key] = ['sitekey' => $key, 'secret' => '0x4SECRET'.Str::random(20), 'name' => $b['name'], 'domains' => $b['domains'], 'mode' => $b['mode']];
            } elseif (! $key) {
                return $ok(array_values(array_map(fn ($w) => array_diff_key($w, ['secret' => 1]), $this->s['widgets'])));
            } elseif ($m === 'DELETE') {
                unset($this->s['widgets'][$key]);

                return $ok([]);
            } elseif (isset($x[2])) {
                $this->s['widgets'][$key]['secret'] = '0x4SECRET'.Str::random(20);
            }

            return isset($this->s['widgets'][$key]) ? $ok($this->s['widgets'][$key]) : [404, ['errors' => [['message' => 'not found']]]];
        }
        if (! preg_match('#^/zones/([^/]+)(/.*)?$#', $p, $x) || ! isset($this->s['zones'][$x[1]])) {
            return [404, ['success' => false, 'errors' => [['message' => 'Not found']]]];
        }
        $this->activate($x[1]);
        $z = &$this->s['zones'][$x[1]];
        $path = $x[2] ?? '';
        if ($path === '') {
            return $ok($brief($z));
        }
        if (preg_match('#^/dns_records(?:/(.+))?$#', $path, $y)) {
            $id = $y[1] ?? null;
            if ($m === 'GET') {
                return $ok(array_values($z['records']));
            }
            if ($m === 'DELETE') {
                unset($z['records'][$id]);

                return $ok(['id' => $id]);
            }
            $id ??= $this->id('rec');
            if (isset($b['data'])) {
                $b['content'] = isset($b['data']['tag']) ? "{$b['data']['flags']} {$b['data']['tag']} \"{$b['data']['value']}\"" : "{$b['data']['weight']} {$b['data']['port']} {$b['data']['target']}";
            }
            $z['records'][$id] = ['id' => $id] + $b;

            return $ok($z['records'][$id]);
        }
        if (preg_match('#^/settings/(\w+)$#', $path, $y)) {
            if ($m === 'PATCH') {
                $z['settings'][$y[1]] = $b['value'];
            }

            return $ok(['id' => $y[1], 'value' => $z['settings'][$y[1]] ?? 'off']);
        }
        if ($path === '/dnssec') {
            if ($m === 'PATCH') {
                $z['dnssec'] = ['status' => 'pending', 'algorithm' => '13', 'flags' => 257, 'public_key' => 'mdsswUyr3DPW132mOi8V9xESWE8jTo0d', 'ds' => $z['name'].'. 3600 IN DS 2371 13 2 1F987CC6583E92DF'];
            } elseif (($z['dnssec']['status'] ?? '') === 'pending' && ($this->s['registrar'][$z['name']]['ds'] ?? []) !== []) {
                $z['dnssec']['status'] = 'active';
            }

            return $ok($z['dnssec'] ?? ['status' => 'disabled']);
        }
        if ($path === '/rulesets') {
            return $ok([['id' => 'm1', 'name' => 'Cloudflare Managed Free Ruleset', 'kind' => 'managed']]);
        }
        if ($path === '/rulesets/phases/http_request_firewall_custom/entrypoint') {
            if ($m === 'PUT') {
                $z['rules'] = $b['rules'];
            }

            return $z['rules'] === null ? [404, ['errors' => [['message' => 'could not find entrypoint ruleset']]]] : $ok(['rules' => $z['rules']]);
        }

        return in_array($path, ['/purge_cache', '/bot_management'], true) ? $ok(['id' => $x[1]]) : [404, ['errors' => [['message' => 'Not found']]]];
    }

    public static function emptyZone(string $fqdn): array
    {
        return ["zones/zone-{$fqdn}" => Simulator::zone("zone-{$fqdn}", $fqdn, 'active')];
    }

    private function activate(string $id): void
    {
        $z = $this->s['zones'][$id];
        $ns = $this->s['registrar'][$z['name']]['ns'] ?? [];
        sort($ns);
        if ($z['status'] === 'pending' && $ns === $z['ns']) {
            $this->s['zones'][$id]['status'] = 'active';
        }
    }
}
