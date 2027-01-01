<?php

namespace App\Infrastructure\Connectors\Coolify;

use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connector;
use App\Infrastructure\Connectors\Platform;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

/**
 * https://coolify.io/docs/api/authorization — openapi.json et contrôleurs d'API du dépôt coollabsio/coolify (v4.7.13) relevés le 01/01/2027.
 *
 * Un service est désigné par son chemin d'API, « applications/{uuid} » ou « services/{uuid} » : une application construite
 * depuis un fichier Compose et un service Compose se présentent pareil ici, mais ne s'écrivent pas au même endroit.
 */
final class Coolify extends Connector implements Platform
{
    protected const NAME = 'Coolify';

    public const LABEL = 'Coolify';

    public const TEXT = 'Serveurs, applications, routes et déploiements.';

    public const HELP = 'Active l’API dans Settings, puis crée un jeton dans Keys & Tokens, API tokens : read, write et deploy. Ajoute read:sensitive pour comparer les variables et modifier les applications Compose.';

    public const DOCS = 'https://coolify.io/docs/api/authorization';

    public const ICON = 'server';

    public const FIELDS = [
        'base_url' => ['label' => 'Adresse', 'type' => 'url', 'placeholder' => 'https://coolify.exemple.fr', 'rules' => ['url:https', 'max:200']],
        'token' => ['label' => 'Jeton d’API', 'secret' => true],
    ];

    public const EXCLUSIVE = true;

    public const DEPLOY_TO_APPLY = true;

    public const RAW_ENV = true;

    protected function base(): string
    {
        return rtrim((string) $this->connection->base_url, '/').'/api/v1';
    }

    /** Coolify range l'explication utile dans « errors » ou « conflicts ». */
    protected function detail(Response $r): string
    {
        $conflicts = array_map(fn ($c) => ($c['domain'] ?? 'Ce nom').' est déjà utilisé par « '.($c['resource_name'] ?? 'une autre ressource').' ».', (array) $r->json('conflicts'));
        $errors = array_filter(Arr::flatten((array) $r->json('errors')), 'is_string');

        return implode(' ', $conflicts ?: $errors) ?: parent::detail($r);
    }

    /** Une page web à la place de l'API ne doit pas passer pour un compte vide. @return array<array-key, mixed> */
    private function read(string $path): array
    {
        $json = $this->call('GET', $path)->json();

        return is_array($json) ? $json : throw new ApiException('invalid', 'Coolify : réponse inattendue. Vérifie l’adresse.');
    }

    public function test(): array
    {
        $applications = $this->read('/applications');
        $version = trim((string) rescue(fn () => $this->call('GET', '/version')->body(), '', false), "\" \n");
        $this->connection->meta = array_merge($this->connection->meta ?? [], preg_match('/^v?\d[\w.-]*$/', $version) ? ['version' => $version] : []);

        return [
            'projects' => self::yes(),
            'servers' => self::probe(fn () => $this->read('/servers'), 'Le jeton ne permet pas de lister les serveurs.'),
            'domains' => self::yes('Écriture vérifiée à la première association. Actif au déploiement suivant.'),
            'deployments' => self::yes('Lancement vérifié au premier redéploiement. L’API ne suit pas ceux des services Compose.'),
            'environment' => match (true) {
                $applications === [] => self::no('Non vérifiable sans application.'),
                array_key_exists('docker_compose_raw', $applications[0]) => self::yes('Modification sur accord uniquement.'),
                default => self::no('Le jeton n’a pas la permission read:sensitive : les valeurs sont masquées.'),
            },
        ];
    }

    /** @return array{servers: list<array<string, mixed>>, services: list<array<string, mixed>>} */
    public function inventory(): array
    {
        $servers = $on = $places = $services = [];
        foreach ($this->read('/servers') as $s) {
            // Le serveur de Coolify lui-même est enregistré sous un nom interne.
            $ip = filter_var($s['settings']['public_ipv4'] ?? $s['ip'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            $servers[] = ['id' => $s['uuid'], 'name' => $s['name'], 'ip' => $ip ?: null];
            foreach ($this->read("/servers/{$s['uuid']}/resources") as $r) {
                $on[$r['uuid']] = $s['uuid'];
            }
        }
        foreach ($this->read('/projects') as $p) {
            foreach ($this->read("/projects/{$p['uuid']}/environments") as $e) {
                $places[$e['id']] = [$p['name'], $e['name']];
            }
        }
        $add = function (string $id, array $r) use (&$services, $on, $places): void {
            [$project, $environment] = $places[$r['environment_id'] ?? 0] ?? ['Sans projet', 'production'];
            $services[] = [
                'type' => str_starts_with($id, 'services/') || ($r['build_pack'] ?? null) === 'dockercompose' ? 'compose' : 'application',
                'id' => $id, 'name' => $r['name'], 'project' => $project, 'environment' => $environment, 'server_id' => $on[$r['uuid']] ?? null,
                'status' => match (strstr(($r['status'] ?? '').':', ':', true)) {
                    'running' => 'done', 'starting', 'restarting' => 'running', 'exited' => 'idle', '' => null, default => 'error'
                },
                // Port tu par l'API : la clé manque, plutôt qu'un port supposé.
                'domains' => array_map(fn ($d) => ['id' => $d['domainId'], 'host' => $d['host'], 'path' => $d['path'], 'service' => $d['serviceName'], 'https' => $d['https'], 'certificate' => $d['certificateType']] + ($d['port'] ? ['port' => $d['port']] : []), self::rows($id, $r)),
            ];
        };
        foreach ($this->read('/applications') as $r) {
            $add("applications/{$r['uuid']}", $r);
        }
        foreach ($this->read('/services') as $r) {
            $add("services/{$r['uuid']}", $this->read("/services/{$r['uuid']}") + $r);
        }

        return ['servers' => $servers, 'services' => $services];
    }

    public function refusal(array $route): ?string
    {
        return match (true) {
            str_contains((string) $route['name'], '*') => 'Coolify n’accepte pas de nom générique.',
            $route['certificate'] === 'custom' => 'Coolify choisit le certificat par serveur ou par application, pas par route. Choisis Let’s Encrypt ou aucun.',
            default => null,
        };
    }

    public function domains(string $type, string $id): array
    {
        return self::rows($id, $this->read("/{$id}"));
    }

    public function attach(string $type, string $id, array $route, ?array $existing): ?string
    {
        $service = (string) ($route['serviceName'] ?? '');
        $url = ($route['https'] ? 'https' : 'http').'://'.$route['host'].':'.$route['port'].($route['path'] === '/' ? '' : $route['path']);
        $new = (array) self::row($id, $service, $url);
        $this->edit($id, $existing, $new, $url);

        return $new['domainId'];
    }

    public function detach(string $type, string $id, string $domainId): void
    {
        $this->edit($id, collect($this->domains($type, $id))->firstWhere('domainId', $domainId), null);
    }

    /**
     * Les noms d'une application forment une seule liste : elle est relue juste avant d'être renvoyée, puis contrôlée.
     *
     * @param  array<string, mixed>|null  $old  route à remplacer, telle que domains() l'a renvoyée
     * @param  array<string, mixed>|null  $new
     */
    private function edit(string $id, ?array $old, ?array $new, ?string $url = null): void
    {
        $aimed = fn (array $d) => in_array($d['domainId'], [$old['domainId'] ?? null, $new['domainId'] ?? null], true);
        try {
            // Le verrou des opérations porte sur un domaine ; deux domaines peuvent partager cette application.
            Cache::lock("coolify:{$this->connection->id}:{$id}", 120)->block(10, function () use ($id, $old, $new, $url, $aimed): void {
                $r = $this->read("/{$id}");
                $rows = self::rows($id, $r);
                if (array_values(array_filter($rows, $aimed)) != array_filter([$old])) {
                    throw new ApiException('conflict', 'Coolify : cette route vient de changer. Relance l’étape pour comparer de nouveau.');
                }
                $before = self::urls($r, write: true);
                $target = (string) ($new['serviceName'] ?? '');
                if ($new && ! isset($before[$target])) {
                    throw new ApiException('invalid', "Coolify : service Compose « {$target} » introuvable.");
                }
                $after = [];
                foreach ($before as $name => $urls) {
                    $after[$name] = [];
                    foreach ($urls as $u) {
                        $row = self::row($id, (string) $name, $u);
                        if (! $row || ! $aimed($row)) {
                            $after[$name][] = $u;
                        } elseif ($url && (string) $name === $target) {
                            $after[$name][] = $url; // même place dans la liste : Coolify se sert de la première adresse ailleurs
                            $url = null;
                        }
                    }
                }
                if ($url) {
                    $after[$target][] = $url;
                }
                $this->call('PATCH', "/{$id}", self::payload($id, $r, $before, $after, $target));
                // Proxy arrêté ou service inconnu : Coolify répond 200 sans rien enregistrer.
                $state = fn (array $rows) => array_map(fn ($d) => $d['domainId'].$d['certificateType'], $rows);
                $now = self::rows($id, $this->read("/{$id}"));
                $kept = array_filter($rows, fn ($d) => ! $aimed($d));
                if ($state(array_values(array_filter($now, $aimed))) !== $state(array_filter([$new])) || array_diff($state($kept), $state($now)) !== []) {
                    throw new ApiException('invalid', 'Coolify a répondu sans enregistrer la liste demandée. Vérifie les domaines de cette application et l’état du proxy dans Coolify.');
                }
            });
        } catch (LockTimeoutException) {
            throw new ApiException('server', 'Coolify : une autre route de cette application est en cours d’écriture.');
        }
    }

    /** @param array<string, mixed> $r @param array<string, list<string>> $before @param array<string, list<string>> $after @return array<string, mixed> */
    private static function payload(string $id, array $r, array $before, array $after, string $target): array
    {
        $item = fn (string $key) => fn (string $name) => ['name' => $name, $key => implode(',', $after[$name])];
        if (str_starts_with($id, 'services/')) {
            // Seuls les conteneurs modifiés partent, la destination en dernier : le nom doit être libre à son tour.
            $names = array_map(strval(...), array_keys(array_filter($after, fn ($urls, $name) => $urls !== $before[$name], ARRAY_FILTER_USE_BOTH)));

            return ['urls' => array_map($item('url'), [...array_diff($names, [$target]), ...array_intersect($names, [$target])])];
        }
        if (($r['build_pack'] ?? null) === 'dockercompose') {
            // Coolify remplace tout le bloc : chaque service y figure.
            return ['docker_compose_domains' => array_map($item('domain'), array_map(strval(...), array_keys($after)))];
        }
        if (data_get($r, 'settings.is_container_label_readonly_enabled') === false) {
            throw new ApiException('unsupported', 'Coolify : les étiquettes de cette application sont gérées à la main, une route ajoutée par l’API n’aurait aucun effet.');
        }

        return ['domains' => implode(',', $after[''])];
    }

    /**
     * Adresses telles que Coolify les garde, par conteneur ; « '' » pour une application simple.
     *
     * @param  array<string, mixed>  $r
     * @return array<string, list<string>>
     */
    private static function urls(array $r, bool $write = false): array
    {
        $split = fn (?string $list) => array_values(array_filter(array_map(trim(...), explode(',', (string) $list))));
        if (isset($r['applications'])) {
            // « url » ajoute à « fqdn » le port du conteneur.
            return array_map($split, array_column(array_map(fn ($a) => ['name' => $a['name'], 'url' => $a['url'] ?? $a['fqdn'] ?? null], $r['applications']), 'url', 'name'));
        }
        if (($r['build_pack'] ?? null) !== 'dockercompose') {
            return ['' => $split($r['fqdn'] ?? null)];
        }
        $names = self::composeNames((string) ($r['docker_compose_raw'] ?? ''));
        if ($write && $names === []) {
            throw new ApiException('forbidden', 'Coolify : le fichier Compose est vide ou masqué. Le jeton doit avoir la permission read:sensitive pour modifier une route sans perdre les autres.');
        }
        $out = array_fill_keys($names, []);
        foreach ((array) json_decode((string) ($r['docker_compose_domains'] ?? ''), true) as $key => $d) {
            // Coolify range parfois « mon-service » sous « mon_service », puis ignore ce nom à l'écriture.
            $same = array_values(array_filter($names, fn ($n) => self::plain($n) === self::plain((string) $key)));
            $name = in_array($key, $names, true) ? $key : ($same[0] ?? $key);
            if ($write && $name === $key && ! in_array($key, $names, true) && $split($d['domain'] ?? null) !== []) {
                throw new ApiException('invalid', "Coolify : « {$key} » a des domaines mais n’est plus dans le fichier Compose. Corrige-le dans Coolify avant de modifier cette application.");
            }
            $out[$name] = [...($out[$name] ?? []), ...$split($d['domain'] ?? null)];
        }

        return $out;
    }

    /**
     * ponytail: lit seulement « services: » en blocs indentés ; symfony/yaml n'est pas installé en production. Une autre écriture donne une liste vide, donc un refus.
     *
     * @return list<string>
     */
    private static function composeNames(string $yaml): array
    {
        if (! preg_match('/^services:[ \t]*(?:#.*)?\R((?:(?:[ \t].*|#.*|)(?:\R|\z))+)/m', $yaml, $block) || ! preg_match('/^( +)[^\s#]/m', $block[1], $indent)) {
            return [];
        }
        preg_match_all('/^'.$indent[1].'["\']?([A-Za-z0-9._-]+)["\']?[ \t]*:/m', $block[1], $m);

        return $m[1];
    }

    private static function plain(string $name): string
    {
        return strtr($name, '-.', '__');
    }

    /** @param array<string, mixed> $r @return list<array<string, mixed>> */
    private static function rows(string $id, array $r): array
    {
        $out = [];
        foreach (self::urls($r) as $name => $urls) {
            foreach ($urls as $u) {
                // La même adresse en HTTP et en HTTPS ne fait qu'une route.
                if (($row = self::row($id, (string) $name, $u)) && ! ($out[$row['domainId']]['https'] ?? false)) {
                    $out[$row['domainId']] = $row;
                }
            }
        }

        return array_values($out);
    }

    /** Coolify ne donne pas d'identifiant à ses domaines. @return array<string, mixed>|null null si l'adresse est illisible : elle est alors laissée telle quelle */
    private static function row(string $id, string $service, string $url): ?array
    {
        $u = parse_url($url);
        if (! isset($u['host'])) {
            return null;
        }
        $host = strtolower($u['host']);
        $path = $u['path'] ?? '/';
        $https = strtolower($u['scheme'] ?? '') === 'https';

        return [
            'domainId' => sha1(implode('|', [$id, self::plain($service), $host, $path])), 'host' => $host, 'path' => $path, 'port' => $u['port'] ?? null, 'port_hidden' => ! isset($u['port']),
            'https' => $https, 'certificateType' => $https ? 'letsencrypt' : 'none', 'serviceName' => $service === '' ? null : $service,
        ];
    }

    public function composeServices(string $id): array
    {
        return array_map(strval(...), array_keys(self::urls($this->read("/{$id}"))));
    }

    public function deployments(string $type, string $id): ?array
    {
        if (str_starts_with($id, 'services/')) {
            return null;
        }
        $production = array_filter($this->read("/deployments/{$id}")['deployments'] ?? [], fn ($d) => (int) ($d['pull_request_id'] ?? 0) === 0);

        return array_values(array_map(fn ($d) => [
            'deploymentId' => $d['deployment_uuid'], 'title' => ($d['commit_message'] ?? null) ?: 'Déploiement', 'createdAt' => $d['created_at'],
            'status' => ['finished' => 'done', 'queued' => 'running', 'in_progress' => 'running'][$d['status']] ?? 'error',
        ], $production));
    }

    public function redeploy(string $type, string $id): void
    {
        [$kind, $uuid] = explode('/', $id);
        $d = (array) $this->call('POST', '/deploy', ['uuid' => $uuid])->json('deployments.0');
        // Un refus arrive aussi en 200, sans identifiant de déploiement ; un service n'en a jamais.
        if (! isset($d['deployment_uuid']) && ! ($kind === 'services' && str_contains($d['message'] ?? '', 'started'))) {
            throw new ApiException('forbidden', 'Coolify : redéploiement refusé. '.($d['message'] ?? ''));
        }
    }

    public function service(string $type, string $id): array
    {
        $lines = $flags = [];
        foreach ($this->read("/{$id}/envs") as $e) {
            if ($e['is_preview'] ?? false) {
                continue;
            }
            $locked = $e['is_shown_once'] ?? false;
            if (! $locked && ! array_key_exists('value', $e)) {
                throw new ApiException('forbidden', 'Coolify : les valeurs sont masquées. Le jeton doit avoir la permission read:sensitive.');
            }
            $lines[] = $e['key'].'='.($locked ? '(verrouillée dans Coolify)' : str_replace(["\r", "\n"], ['', '\n'], (string) $e['value']));
            $flags[$e['key']] = ['is_literal' => $e['is_literal'] ?? false, 'is_multiline' => $e['is_multiline'] ?? false, 'is_shown_once' => $locked];
        }

        return ['id' => $id, 'env' => implode("\n", $lines), 'flags' => $flags];
    }

    /** N'envoie que les variables visées, avec leurs réglages actuels : certaines versions les remettent à zéro sinon. */
    public function saveEnvironment(string $type, array $service, string $env, array $values): void
    {
        $data = array_map(fn (string $key) => ['key' => $key, 'value' => $values[$key]] + ($service['flags'][$key] ?? ['is_literal' => true, 'is_multiline' => false, 'is_shown_once' => false]), array_keys($values));
        $this->call('PATCH', "/{$service['id']}/envs/bulk", ['data' => $data]);
    }
}
