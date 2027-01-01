<?php

namespace App\Infrastructure\Connectors\Dokploy;

use App\Infrastructure\Demo\DemoApi;
use Psr\Http\Message\RequestInterface;

final class DokployDemo extends DemoApi
{
    public function handle(string $m, string $p, array $q, array $b, RequestInterface $r): array
    {
        $p = substr($p, 5); // « /api/ »
        $server = strstr($r->getUri()->getHost(), '.', true);
        $d = &$this->s['dokploy'][$server];
        $d ??= ['ip' => '198.18.0.1', 'services' => [], 'domains' => [], 'deployments' => []];
        $id = (string) ($q['applicationId'] ?? $q['composeId'] ?? $b['applicationId'] ?? $b['composeId'] ?? '');
        switch ($p) {
            case 'project.all':
                $projects = [];
                foreach ($d['services'] as $sid => $s) {
                    [$list, $key, $status] = $s['type'] === 'compose' ? ['compose', 'composeId', 'composeStatus'] : ['applications', 'applicationId', 'applicationStatus'];
                    $projects[$s['project']]['name'] = $s['project'];
                    $projects[$s['project']]['environments'][$s['environment']]['name'] = $s['environment'];
                    $projects[$s['project']]['environments'][$s['environment']][$list][] = [$key => $sid, 'name' => $s['name'], $status => $s['status'], 'serverId' => null];
                }

                return [200, array_values(array_map(fn ($x) => ['environments' => array_values($x['environments'])] + $x, $projects))];
            case 'server.all': return [200, []];
            case 'settings.getIp': return [200, $d['ip']];
            case 'settings.getDokployVersion': return [200, 'v0.27.1'];
            case 'application.one':
            case 'compose.one':
                return isset($d['services'][$id]) ? [200, [strstr($p, '.', true).'Id' => $id, 'env' => $d['services'][$id]['env'] ?? ''] + $d['services'][$id]] : [404, ['message' => 'Not found']];
            case 'compose.loadServices': return [200, $d['services'][$id]['compose'] ?? []];
            case 'domain.byApplicationId':
            case 'domain.byComposeId': return [200, array_values(array_filter($d['domains'], fn ($x) => ($x['applicationId'] ?? $x['composeId'] ?? null) === $id))];
            case 'domain.create':
                $new = $this->id('dom');
                $d['domains'][$new] = ['domainId' => $new] + $b;

                return [200, $d['domains'][$new]];
            case 'domain.update':
                $d['domains'][$b['domainId']] = $b + $d['domains'][$b['domainId']];

                return [200, []];
            case 'domain.delete':
                unset($d['domains'][$b['domainId']]);

                return [200, []];
            case 'deployment.all':
            case 'deployment.allByCompose': return [200, $d['deployments'][$id] ?? []];
            case 'backup.manualBackupCompose': return [200, true];
            case 'application.saveEnvironment':
            case 'compose.update':
                $d['services'][$id]['env'] = $b['env'];

                return [200, true];
            case 'application.redeploy':
            case 'compose.redeploy':
            case 'compose.deploy':
                array_unshift($d['deployments'][$id], ['deploymentId' => $this->id('dep'), 'title' => $b['title'] ?? 'Déploiement', 'status' => 'done', 'createdAt' => now()->toIso8601String()]);

                return [200, []];
        }

        return [404, ['message' => 'Not found']];
    }

    public static function emptyService(): array
    {
        return ['type' => 'application', 'id' => 'app1', 'state' => ['dokploy/dokploy' => ['ip' => '1.1.1.1', 'domains' => [], 'deployments' => ['app1' => []], 'services' => [
            'app1' => ['type' => 'application', 'name' => 'site', 'project' => 'Client', 'environment' => 'production', 'status' => 'done', 'env' => ''],
        ]]]];
    }
}
