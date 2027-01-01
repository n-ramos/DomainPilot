<?php

namespace App\Infrastructure\Connectors\Resend;

use App\Infrastructure\Demo\DemoApi;
use App\Infrastructure\Demo\Simulator;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;

final class ResendDemo extends DemoApi
{
    public function handle(string $m, string $p, array $q, array $b, RequestInterface $r): array
    {
        $d = &$this->s['resend'];
        if ($p === '/emails') {
            $key = $r->getHeaderLine('Idempotency-Key');
            foreach ($d['emails'] as $id => $e) {
                if ($e['key'] === $key) {
                    return [200, ['id' => $id]];
                }
            }
            $id = $this->id('mail');
            $d['emails'][$id] = ['key' => $key, 'token' => substr($r->getHeaderLine('Authorization'), 7)] + $b;

            return [200, ['id' => $id]];
        }
        if ($p === '/api-keys') {
            $id = $this->id('key');
            $d['keys'][$id] = ['id' => $id, 'token' => 're_sim_'.Str::random(20), 'domain_id' => $b['domain_id'] ?? null, 'permission' => $b['permission']];

            return [201, ['id' => $id, 'token' => $d['keys'][$id]['token']]];
        }
        if (preg_match('#^/api-keys/(.+)$#', $p, $x)) {
            unset($d['keys'][$x[1]]);

            return [200, []];
        }
        if ($p === '/domains' && $m === 'POST') {
            $id = $this->id('rsd');
            $n = $b['name'];
            $row = fn (string $rec, string $type, string $name, string $value, ?int $prio = null) => ['record' => $rec, 'type' => $type, 'name' => $name, 'value' => $value, 'ttl' => 'Auto', 'status' => 'not_started'] + ($prio ? ['priority' => $prio] : []);
            $d['domains'][$id] = ['id' => $id, 'name' => $n, 'status' => 'not_started', 'region' => $b['region'], 'records' => [
                $row('SPF', 'MX', ($b['custom_return_path'] ?? 'send').'.'.$n, 'feedback-smtp.eu-west-1.amazonses.com', 10),
                $row('SPF', 'TXT', ($b['custom_return_path'] ?? 'send').'.'.$n, 'v=spf1 include:amazonses.com ~all'),
                $row('DKIM', 'TXT', 'resend._domainkey.'.$n, 'p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQDemo'),
                $row('Receiving', 'MX', $n, 'inbound-smtp.eu-west-1.amazonaws.com', 10),
            ]];

            return [201, $d['domains'][$id]];
        }
        if ($p === '/domains') {
            $rows = array_values(array_map(fn ($x) => array_diff_key($x, ['records' => 1]), $d['domains']));
            $start = isset($q['after']) ? (int) array_search($q['after'], array_column($rows, 'id'), true) + 1 : 0;
            $size = min((int) ($q['limit'] ?? 20), $this->s['resend']['page_size'] ?? 100);

            return [200, ['data' => array_slice($rows, $start, $size), 'has_more' => $start + $size < count($rows)], $d['headers'] ?? []];
        }
        if (preg_match('#^/domains/([^/]+)(/verify)?$#', $p, $x) && isset($d['domains'][$x[1]])) {
            $dom = &$d['domains'][$x[1]];
            if (isset($x[2])) {
                $all = true;
                foreach ($dom['records'] as $i => $rec) {
                    if ($rec['record'] !== 'Receiving') {
                        $found = in_array($rec['value'], Simulator::published($rec['type'], $rec['name'], $this->s), true);
                        $dom['records'][$i]['status'] = $found ? 'verified' : 'pending';
                        $all = $all && $found;
                    }
                }
                $dom['status'] = $all ? 'verified' : 'pending';
            }

            return [200, $dom];
        }

        return [404, ['message' => 'Not found']];
    }

    public function authorized(RequestInterface $r): bool
    {
        $token = substr($r->getHeaderLine('Authorization'), 7);

        return $token === (string) config('domainpilot.resend.admin_key') || in_array($token, array_column($this->s['resend']['keys'], 'token'), true);
    }
}
