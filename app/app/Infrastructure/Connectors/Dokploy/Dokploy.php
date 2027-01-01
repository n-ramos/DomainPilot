<?php

namespace App\Infrastructure\Connectors\Dokploy;

use App\Infrastructure\Connectors\Connector;
use App\Infrastructure\Connectors\Platform;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** https://docs.dokploy.com/docs/api — openapi.json du dépôt relevé le 31/12/2026. Aucune commande globale Docker ou Traefik. */
final class Dokploy extends Connector implements Platform
{
    protected const NAME = 'Dokploy';

    public const LABEL = 'Dokploy';

    public const TEXT = 'Serveurs, applications, routes et déploiements.';

    public const HELP = 'Dans Dokploy : Settings, Profile, API/CLI. Donne à la clé les seuls droits utiles.';

    public const DOCS = 'https://docs.dokploy.com/docs/api';

    public const ICON = 'server';

    public const FIELDS = [
        'base_url' => ['label' => 'Adresse', 'type' => 'url', 'placeholder' => 'https://dokploy.exemple.fr', 'rules' => ['url:https', 'max:200']],
        'token' => ['label' => 'Clé d’API', 'secret' => true],
    ];

    private int $timeout = 20;

    protected function base(): string
    {
        return rtrim((string) $this->connection->base_url, '/').'/api';
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl($this->base())->withHeaders(['x-api-key' => $this->token()])->acceptJson()->asJson()
            ->timeout($this->timeout)->connectTimeout(5)->withoutRedirecting();
    }

    public function test(): array
    {
        $this->call('GET', '/project.all');
        $version = rescue(fn () => $this->call('GET', '/settings.getDokployVersion')->json(), null, false);
        $this->connection->meta = array_merge($this->connection->meta ?? [], array_filter(['version' => is_string($version) ? $version : null]));

        return [
            'projects' => self::yes(),
            'servers' => self::probe(fn () => $this->call('GET', '/server.all'), 'La clé ne permet pas de lister les serveurs distants.'),
            'domains' => self::yes('Écriture vérifiée à la première association.'),
            'deployments' => self::yes(),
            'environment' => self::yes('Modification sur accord uniquement.'),
        ];
    }

    /** @return array{servers: list<array<string, mixed>>, services: list<array<string, mixed>>} */
    public function inventory(): array
    {
        $servers = array_map(fn ($s) => ['id' => $s['serverId'], 'name' => $s['name'], 'ip' => $s['ipAddress'] ?? null], rescue(fn () => (array) $this->call('GET', '/server.all')->json(), [], false));
        $localIp = rescue(fn () => $this->call('GET', '/settings.getIp')->json(), null, false);
        array_unshift($servers, ['id' => null, 'name' => 'Serveur Dokploy', 'ip' => is_string($localIp) && $localIp !== '' ? $localIp : null]);
        $services = [];
        foreach ((array) $this->call('GET', '/project.all')->json() as $p) {
            // Avant la v0.25, les services étaient rattachés directement au projet.
            foreach ($p['environments'] ?? [['name' => 'production'] + $p] as $env) {
                foreach (['applications' => ['application', 'applicationId'], 'compose' => ['compose', 'composeId']] as $list => [$type, $key]) {
                    foreach ($env[$list] ?? [] as $s) {
                        $domains = array_map(fn ($d) => ['id' => $d['domainId'], 'host' => $d['host'], 'path' => $d['path'] ?? '/', 'port' => $d['port'] ?? null, 'service' => $d['serviceName'] ?? null, 'https' => $d['https'] ?? false, 'certificate' => $d['certificateType'] ?? 'none'], $this->domains($type, $s[$key]));
                        $services[] = ['type' => $type, 'id' => $s[$key], 'name' => $s['name'], 'project' => $p['name'], 'environment' => $env['name'] ?? 'production', 'server_id' => $s['serverId'] ?? null, 'status' => $s['applicationStatus'] ?? $s['composeStatus'] ?? null, 'domains' => $domains];
                    }
                }
            }
        }

        return ['servers' => $servers, 'services' => $services];
    }

    /** @return array<string, mixed> */
    public function service(string $type, string $id): array
    {
        return (array) $this->call('GET', $type === 'compose' ? '/compose.one' : '/application.one', [$type.'Id' => $id])->json();
    }

    /** @return list<string> */
    public function composeServices(string $id): array
    {
        return array_values((array) $this->call('GET', '/compose.loadServices', ['composeId' => $id])->json());
    }

    /** @return list<array<string, mixed>> */
    public function domains(string $type, string $id): array
    {
        return (array) $this->call('GET', $type === 'compose' ? '/domain.byComposeId' : '/domain.byApplicationId', [$type.'Id' => $id])->json();
    }

    public function refusal(array $route): ?string
    {
        return null;
    }

    public function attach(string $type, string $id, array $route, ?array $existing): ?string
    {
        if (! $existing) {
            return $this->call('POST', '/domain.create', $route + [$type.'Id' => $id, 'domainType' => $type])->json('domainId');
        }
        // Les champs non gérés ici (middlewares, chemin interne…) sont renvoyés tels quels.
        $keep = array_intersect_key($existing, array_flip(['customEntrypoint', 'customCertResolver', 'domainType', 'internalPath', 'stripPath', 'middlewares', 'forwardAuthEnabled']));
        $this->call('POST', '/domain.update', $route + $keep + ['domainId' => $existing['domainId']]);

        return $existing['domainId'];
    }

    public function detach(string $type, string $id, string $domainId): void
    {
        $this->call('POST', '/domain.delete', ['domainId' => $domainId]);
    }

    /** @return list<array<string, mixed>> */
    public function deployments(string $type, string $id): array
    {
        return (array) $this->call('GET', $type === 'compose' ? '/deployment.allByCompose' : '/deployment.all', [$type.'Id' => $id])->json();
    }

    /** Le bloc entier est remplacé ; le reste du service est renvoyé intact. */
    public function saveEnvironment(string $type, array $service, string $env, array $values): void
    {
        $type === 'compose'
            ? $this->call('POST', '/compose.update', ['composeId' => $service['composeId'], 'env' => $env])
            : $this->call('POST', '/application.saveEnvironment', ['applicationId' => $service['applicationId'], 'env' => $env, 'buildArgs' => $service['buildArgs'] ?? null, 'buildSecrets' => $service['buildSecrets'] ?? null, 'createEnvFile' => $service['createEnvFile'] ?? true]);
    }

    public function redeploy(string $type, string $id): void
    {
        $this->call('POST', "/{$type}.redeploy", [$type.'Id' => $id, 'title' => 'DomainPilot']);
    }

    /** Dokploy répond une fois la sauvegarde terminée, ou par une erreur. */
    public function backupCompose(string $backupId): void
    {
        $this->timeout = 200;
        try {
            $this->call('POST', '/backup.manualBackupCompose', ['backupId' => $backupId]);
        } finally {
            $this->timeout = 20;
        }
    }

    /** Récupère le dépôt puis reconstruit, contrairement à redeploy(). */
    public function deployCompose(string $id, string $title): void
    {
        $this->call('POST', '/compose.deploy', ['composeId' => $id, 'title' => $title]);
    }
}
