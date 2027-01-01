<?php

namespace App\Infrastructure\Connectors\Coolify;

use App\Infrastructure\Demo\DemoApi;
use Psr\Http\Message\RequestInterface;

/** Comme la version 4.7 : ports tus sur les applications, refus en 200 de /deploy, valeurs masquées sans read:sensitive. */
final class CoolifyDemo extends DemoApi
{
    public function handle(string $m, string $p, array $q, array $b, RequestInterface $r): array
    {
        $d = &$this->s['coolify'][strstr($r->getUri()->getHost(), '.', true)];
        $d = ($d ?? []) + ['ip' => '198.18.0.2', 'resources' => [], 'sensitive' => true, 'proxy' => true, 'deploy' => true];
        $parts = explode('/', substr($p, 8)); // « /api/v1/ »
        [$kind, $uuid, $sub] = $parts + ['', '', ''];
        $of = fn (string $k) => array_filter($d['resources'], fn ($x) => $x['kind'] === $k);
        $projects = array_values(array_unique(array_column($d['resources'], 'project')));
        $missing = [404, ['message' => 'Not found.']];
        if ($kind === 'version') {
            return [200, '4.7.13'];
        }
        if ($kind === 'servers') {
            return [200, $uuid === '' ? [['uuid' => 'srv1', 'name' => 'localhost', 'ip' => 'host.docker.internal', 'settings' => ['public_ipv4' => $d['ip']]]]
                : array_map(fn ($id, $x) => ['uuid' => $id, 'name' => $x['name'], 'status' => $x['status']], array_keys($d['resources']), $d['resources'])];
        }
        if ($kind === 'projects') {
            return [200, $uuid === '' ? array_map(fn ($i, $n) => ['id' => $i, 'uuid' => "p{$i}", 'name' => $n], array_keys($projects), $projects) : [['id' => (int) substr($uuid, 1) + 1, 'uuid' => "e{$uuid}", 'name' => 'production']]];
        }
        if ($kind === 'deploy') {
            $x = $d['resources'][$b['uuid']] ?? null;
            if (! $x || ! $d['deploy']) {
                return $x ? [200, ['deployments' => [['message' => 'Unauthorized to deploy this resource.', 'resource_uuid' => $b['uuid']]]]] : $missing;
            }
            if ($x['kind'] === 'services') {
                return [200, ['deployments' => [['message' => "Service {$x['name']} started. It could take a while, be patient.", 'resource_uuid' => $b['uuid']]]]];
            }
            $id = $this->id('dep');
            $d['resources'][$b['uuid']]['deployments'][] = ['deployment_uuid' => $id, 'status' => 'finished', 'created_at' => now()->toIso8601ZuluString(), 'commit_message' => null, 'pull_request_id' => 0];

            return [200, ['deployments' => [['message' => 'Application deployment queued.', 'resource_uuid' => $b['uuid'], 'deployment_uuid' => $id]]]];
        }
        if ($kind === 'deployments') {
            $list = $d['resources'][$sub]['deployments'] ?? [];

            return [200, ['count' => count($list), 'deployments' => $list]];
        }
        if (! in_array($kind, ['applications', 'services'], true)) {
            return $missing;
        }
        $show = fn (string $id, array $x, bool $full) => $this->show($id, $x, $full, $d['sensitive'], $projects);
        if ($uuid === '') {
            return [200, array_map(fn ($id, $x) => $show($id, $x, false), array_keys($of($kind)), $of($kind))];
        }
        if (! isset($of($kind)[$uuid])) {
            return $missing;
        }
        $x = &$d['resources'][$uuid];
        if ($sub === 'envs') {
            if ($m === 'GET') {
                return [200, array_map(fn ($e) => $d['sensitive'] && ! ($e['is_shown_once'] ?? false) ? $e : array_diff_key($e, ['value' => 1]), array_values($x['envs']))];
            }
            foreach ($b['data'] as $e) {
                $x['envs'][$e['key']] = $e + ['is_preview' => false];
            }

            return [201, array_values($x['envs'])];
        }
        if ($m === 'GET') {
            return [200, $show($uuid, $x, true)];
        }

        return $this->write($d, $uuid, $b);
    }

    /** @param array<string, mixed> $x @param list<string> $projects @return array<string, mixed> */
    private function show(string $id, array $x, bool $full, bool $sensitive, array $projects): array
    {
        $bare = fn (array $urls) => implode(',', array_map(fn ($u) => preg_replace('#^(https?://[^/:]+):\d+#', '$1', $u), $urls)) ?: null;
        $out = ['uuid' => $id, 'name' => $x['name'], 'status' => $x['status'], 'environment_id' => array_search($x['project'], $projects, true) + 1];
        if ($x['kind'] === 'services') {
            return $out + ($full ? ['applications' => array_map(fn ($n, $u) => ['name' => $n, 'fqdn' => $bare($u), 'url' => implode(',', $u) ?: null], array_keys($x['urls']), $x['urls'])] : []);
        }
        $compose = $x['build_pack'] === 'dockercompose';

        return $out + ['build_pack' => $x['build_pack'], 'fqdn' => $compose ? null : $bare($x['urls']['']), 'settings' => ['is_container_label_readonly_enabled' => $x['labels'] ?? true],
            'docker_compose_domains' => $compose ? json_encode(array_map(fn ($u) => ['domain' => $bare($u)], array_filter($x['urls']))) : null,
        ] + ($sensitive ? ['docker_compose_raw' => $compose ? "services:\n".implode('', array_map(fn ($n) => "  {$n}:\n    image: exemple\n", array_keys($x['urls']))) : null] : []);
    }

    /** @param array<string, mixed> $d @param array<string, mixed> $b @return array{int, mixed} */
    private function write(array &$d, string $uuid, array $b): array
    {
        $x = &$d['resources'][$uuid];
        $split = fn (?string $list) => array_values(array_filter(explode(',', (string) $list)));
        $key = fn (string $u) => strtolower((string) parse_url($u, PHP_URL_HOST)).'/'.trim((string) parse_url($u, PHP_URL_PATH), '/');
        $new = match (true) {
            isset($b['urls']) => array_map($split, array_column($b['urls'], 'url', 'name')) + $x['urls'],
            isset($b['docker_compose_domains']) => array_intersect_key(array_map($split, array_column($b['docker_compose_domains'], 'domain', 'name')), $x['urls']) + array_map(fn () => [], $x['urls']),
            default => ['' => $split($b['domains'] ?? '')],
        };
        foreach ($d['resources'] as $id => $other) {
            foreach ($id === $uuid ? [] : array_merge(...array_values($other['urls'])) as $taken) {
                foreach (array_merge(...array_values($new)) as $u) {
                    if ($key($u) === $key($taken)) {
                        return [409, ['message' => 'Domain conflicts detected. Use force_domain_override=true to proceed.', 'conflicts' => [['domain' => parse_url($u, PHP_URL_HOST), 'resource_name' => $other['name']]]]];
                    }
                }
            }
        }
        if ($d['proxy']) {
            // Une adresse renvoyée sans port garde le sien.
            $known = collect($x['urls'])->flatten()->filter(fn ($u) => parse_url($u, PHP_URL_PORT))->keyBy($key);
            $x['urls'] = array_map(fn ($urls) => array_map(fn ($u) => parse_url($u, PHP_URL_PORT) ? $u : $known->get($key($u), $u), $urls), $new);
        }

        return [200, ['uuid' => $uuid]];
    }

    public static function emptyService(): array
    {
        return ['type' => 'application', 'id' => 'applications/app1', 'state' => ['coolify/coolify' => ['ip' => '1.1.1.1', 'resources' => [
            'app1' => ['kind' => 'applications', 'build_pack' => 'nixpacks', 'name' => 'site', 'project' => 'Client', 'status' => 'running:healthy', 'urls' => ['' => []], 'envs' => [], 'deployments' => []],
        ]]]];
    }
}
