<?php

namespace App\Application;

use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Dokploy\Dokploy;
use App\Models\Connection;
use App\Models\Workspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Mise à jour de DomainPilot. Par le Dokploy qui l'héberge, elle se lance d'ici ; ailleurs, l'écran donne les commandes :
 * sans le socket Docker, jamais monté, l'application ne peut pas remplacer ses propres conteneurs.
 */
final class Update
{
    private const CHECK = 'domainpilot:update:check';

    private const STATE = 'domainpilot:update:state';

    public static function current(): string
    {
        return (string) data_get(json_decode((string) file_get_contents(base_path('package.json')), true), 'version');
    }

    /** Version plus récente déjà relevée, sans appel réseau. */
    public static function available(): ?string
    {
        $latest = data_get(self::lastCheck(), 'latest');

        return $latest !== null && version_compare($latest, self::current(), '>') ? $latest : null;
    }

    /** Annonce de la barre latérale ; « ready » si l'installation se lance d'ici. @return array{version: string, ready: bool}|null */
    public static function notice(): ?array
    {
        $check = self::lastCheck();

        return ($version = self::available()) ? ['version' => $version, 'ready' => $check['server'] !== null && $check['backup'] && ! self::running()] : null;
    }

    /** @return array<string, mixed>|null */
    public static function lastCheck(): ?array
    {
        return Cache::get(self::CHECK);
    }

    /** Relit Dokploy et le dépôt. @return array<string, mixed> */
    public static function check(Workspace $ws): array
    {
        $out = ['at' => now()->toIso8601String(), 'latest' => null, 'branch' => null, 'server' => null, 'backup' => false, 'manual' => false, 'error' => null];
        try {
            if (! $self = self::locate($ws)) {
                $out['manual'] = true;
                [$out['latest'], $out['error']] = self::released();
            } else {
                [$connection, $id] = $self;
                $service = (new Dokploy($connection))->service('compose', $id);
                $out = ['server' => $connection->name, 'branch' => $service['branch'] ?? null, 'backup' => self::backupId($service) !== null] + $out;
                [$out['latest'], $out['error']] = self::latest($service);
            }
        } catch (ApiException $e) {
            $out['error'] = $e->getMessage();
        }
        // GitHub muet une fois : l'annonce reste. Deux fois de suite, elle s'efface. L'installation relit la version de toute façon.
        if ($out['error'] !== null && data_get(self::lastCheck(), 'error') === null) {
            $out['latest'] ??= self::available();
        }
        Cache::forever(self::CHECK, $out);

        return $out;
    }

    /** La pile Compose dont une route porte l'adresse de DomainPilot. @return array{Connection, string}|null */
    public static function locate(Workspace $ws): ?array
    {
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        foreach ($ws->connections()->where('provider', 'dokploy')->where('status', '!=', 'disconnected')->orderBy('id')->get() as $c) {
            foreach ((array) data_get($c->inventory, 'services') as $s) {
                if ($s['type'] === 'compose' && in_array($host, array_map('strtolower', array_column($s['domains'] ?? [], 'host')), true)) {
                    return [$c, $s['id']];
                }
            }
        }

        return null;
    }

    /** Sauvegarde Dokploy de la base de DomainPilot. @param array<string, mixed> $service */
    public static function backupId(array $service): ?string
    {
        return collect($service['backups'] ?? [])->first(fn ($b) => ($b['databaseType'] ?? null) === 'postgres' && ($b['database'] ?? null) === config('database.connections.pgsql.database'))['backupId'] ?? null;
    }

    /** Version publiée sur la branche que Dokploy déploie. @param array<string, mixed> $service @return array{string|null, string|null} version, erreur */
    public static function latest(array $service): array
    {
        if (($service['sourceType'] ?? null) !== 'github' || ! isset($service['owner'], $service['repository'], $service['branch'])) {
            return [null, 'La version publiée ne se lit que pour un dépôt GitHub relié à Dokploy.'];
        }
        $dir = trim(dirname((string) ($service['composePath'] ?? '')), './');

        return self::github("{$service['owner']}/{$service['repository']}/contents/".ltrim("{$dir}/package.json", '/'), ['ref' => $service['branch']], 'version');
    }

    /** Dernière release, créée une fois ses images publiées. @return array{string|null, string|null} version, erreur */
    private static function released(): array
    {
        return self::github(config('domainpilot.repository').'/releases/latest', [], 'tag_name');
    }

    /** @param array<string, string> $query @return array{string|null, string|null} version, erreur */
    private static function github(string $path, array $query, string $key): array
    {
        $token = (string) config('domainpilot.update_token');
        try {
            $r = Http::withHeaders(['Accept' => 'application/vnd.github.raw+json'])->when($token !== '', fn ($h) => $h->withToken($token))
                ->timeout(10)->connectTimeout(5)->withoutRedirecting()->get("https://api.github.com/repos/{$path}", $query);
        } catch (ConnectionException) {
            return [null, 'GitHub ne répond pas. Réessaie dans un moment.'];
        }
        $version = $r->successful() ? data_get(json_decode($r->body(), true), $key) : null;
        if (is_string($version) && preg_match('/^v?(\d{1,4}(?:\.\d{1,4}){2})$/', $version, $m) === 1) {
            return [$m[1], null];
        }

        return [null, match ($r->status()) {
            401 => 'GitHub refuse DOMAINPILOT_UPDATE_TOKEN : jeton expiré ou révoqué.',
            403, 429 => 'GitHub limite les lectures ou refuse l’accès. Réessaie plus tard ou vérifie les droits du jeton.',
            404 => $token === '' ? 'Le dépôt est privé ou n’a rien publié. S’il est privé, crée sur GitHub un jeton « fine-grained » limité à ce dépôt, avec le seul droit Contents en lecture, puis mets-le dans la variable DOMAINPILOT_UPDATE_TOKEN du serveur.' : 'Le jeton GitHub ne donne pas accès au dépôt, ou rien n’est encore publié.',
            default => 'La version publiée n’a pas pu être lue.',
        }];
    }

    /** @param array<string, mixed> $state */
    public static function put(array $state): void
    {
        Cache::put(self::STATE, $state + ['at' => now()->toIso8601String()] + (Cache::get(self::STATE) ?? []), now()->addDay());
    }

    public static function begin(string $version, int $connectionId, string $composeId): void
    {
        Cache::put(self::STATE, ['status' => 'queued', 'from' => self::current(), 'to' => $version, 'connection_id' => $connectionId, 'compose_id' => $composeId, 'message' => null, 'at' => now()->toIso8601String()], now()->addDay());
    }

    /** Une tâche restée en file après l'annonce d'un abandon, ou doublée par une relance, ne doit plus rien installer. */
    public static function claim(): bool
    {
        return Cache::lock('domainpilot:update', 10)->block(5, function (): bool {
            $queued = data_get(Cache::get(self::STATE), 'status') === 'queued';
            if ($queued) {
                self::put(['status' => 'backup']);
            }

            return $queued;
        });
    }

    public static function running(): bool
    {
        return in_array(data_get(Cache::get(self::STATE), 'status'), ['queued', 'backup', 'deploying'], true);
    }

    /** État affiché ; relit le déploiement chez Dokploy tant qu'il n'est pas terminé. @return array<string, mixed>|null */
    public static function state(): ?array
    {
        $state = Cache::get(self::STATE);
        if (data_get($state, 'status') === 'deploying' && $c = Connection::find($state['connection_id'])) {
            $d = rescue(fn () => collect((new Dokploy($c))->deployments('compose', $state['compose_id']))->sortByDesc('createdAt')->first(), null, false);
            $seen = $d && $d['deploymentId'] !== ($state['previous'] ?? null);
            match (true) {
                $seen && $d['status'] === 'done' => self::put(['status' => 'done', 'message' => null]),
                $seen && $d['status'] === 'error' => self::put(['status' => 'failed', 'message' => 'Le déploiement a échoué. Consulte ses journaux dans Dokploy.']),
                now()->diffInMinutes($state['at'], true) > 30 => self::put(['status' => 'failed', 'message' => 'Dokploy n’annonce pas la fin du déploiement. Vérifie-le dans son interface avant de recommencer.']),
                default => null,
            };
        } elseif (self::running() && now()->diffInMinutes($state['at'], true) > 15) {
            self::put(['status' => 'failed', 'message' => 'La mise à jour s’est interrompue avant le déploiement. Rien n’a été installé.']);
        }

        return ($s = Cache::get(self::STATE)) ? array_intersect_key($s, array_flip(['status', 'from', 'to', 'message', 'at'])) : null;
    }
}
