<?php

namespace App\Infrastructure\Connectors\Google;

use App\Infrastructure\Demo\DemoApi;
use App\Infrastructure\Demo\Simulator;
use Psr\Http\Message\RequestInterface;

final class GoogleDemo extends DemoApi
{
    public function handle(string $m, string $p, array $q, array $b, RequestInterface $r): array
    {
        $g = &$this->s['google'];
        $site = data_get($b, 'site.identifier');
        if ($p === '/siteVerification/v1/token') {
            return [200, ['token' => 'google-site-verification='.substr(hash('sha256', $site), 0, 32)]];
        }
        if ($p === '/siteVerification/v1/webResource') {
            if ($m === 'GET') {
                return [200, ['items' => []]];
            }
            if (! in_array('google-site-verification='.substr(hash('sha256', $site), 0, 32), Simulator::published('TXT', $site, $this->s), true)) {
                return [400, ['error' => ['message' => 'The necessary verification token could not be found on your site.']]];
            }
            $g['verified'][] = $site;

            return [200, []];
        }
        if ($p === '/webmasters/v3/sites') {
            return [200, ['siteEntry' => array_map(fn ($s) => ['siteUrl' => $s, 'permissionLevel' => 'siteOwner'], $g['sites'])]];
        }
        if (str_ends_with($p, '/searchAnalytics/query')) {
            $dim = $b['dimensions'][0] ?? null;
            $seed = crc32($p) % 40;
            $row = fn (?string $k, int $c) => ($k === null ? [] : ['keys' => [$k]]) + ['clicks' => $c, 'impressions' => $c * 23 + $seed, 'ctr' => $c / max(1, $c * 23 + $seed), 'position' => 8.4 + $seed / 10];

            return [200, ['rows' => match ($dim) {
                null => [$row(null, $b['endDate'] > now()->subDays(20)->toDateString() ? 184 + $seed : 151 + $seed)],
                'query' => array_map(fn ($k, $i) => $row($k, 40 - $i * 9), ['suivi de chantier', 'logiciel devis artisan', 'gestion planning équipe', 'facturation simple'], range(0, 3)),
                'page' => array_map(fn ($k, $i) => $row('https://'.explode(':', explode('/', $p)[4])[1].$k, 60 - $i * 17), ['/', '/tarifs', '/guide'], range(0, 2)),
                default => array_map(fn ($i) => $row(now()->subDays(32 - $i)->toDateString(), 4 + (int) (3 * sin($i / 3)) + $i % 3), range(0, ($b['rowLimit'] ?? 30) - 1)),
            }]];
        }
        if ($m === 'PUT' && preg_match('#^/webmasters/v3/sites/([^/]+)#', $p, $x)) {
            $g['sites'] = array_values(array_unique([...$g['sites'], $x[1]]));

            return [204, []];
        }

        return [404, []];
    }
}
