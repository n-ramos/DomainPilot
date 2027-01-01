<?php

namespace App\Infrastructure\Connectors\Cloudflare;

use App\Domain\Dns\BindFile;
use App\Domain\Dns\Record;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connector;
use App\Infrastructure\Connectors\DnsProvider;
use Illuminate\Http\Client\Response;

/** https://developers.cloudflare.com/api/ — schéma OpenAPI 4.0.0 relevé le 31/12/2026. */
final class Cloudflare extends Connector implements DnsProvider
{
    protected const NAME = 'Cloudflare';

    public const BASE = 'https://api.cloudflare.com/client/v4';

    public const LABEL = 'Cloudflare';

    public const TEXT = 'Zones DNS, HTTPS, WAF, DNSSEC, cache et Turnstile.';

    public const HELP = 'Un jeton d’API limité à tes zones. Droits : Zone, DNS, Zone Settings, Zone WAF, Cache Purge, Analytics, et Turnstile au niveau du compte.';

    public const DOCS = 'https://developers.cloudflare.com/api/';

    public const ICON = 'cloud';

    public const FIELDS = [
        'token' => ['label' => 'Jeton d’API', 'secret' => true],
        'account_id' => ['label' => 'Identifiant du compte', 'optional' => true, 'hint' => 'Utile si ton jeton donne accès à plusieurs comptes.', 'rules' => ['max:64', 'alpha_num']],
    ];

    public function test(): array
    {
        // Un jeton de compte ne passe pas /user/tokens/verify : la lecture des zones fait foi.
        $zones = $this->call('GET', '/zones', ['per_page' => 5])->json();
        $account = $this->accountId() ?: data_get($zones, 'result.0.account.id');
        if (! $account) {
            $account = rescue(fn () => $this->call('GET', '/accounts', ['per_page' => 5])->json('result.0.id'), null, false);
        }
        if ($account) {
            $this->connection->meta = array_merge($this->connection->meta ?? [], ['account_id' => $account]);
        }
        $zone = data_get($zones, 'result.0.id');
        $on = fn (string $path, string $permission) => $zone
            ? self::probe(fn () => $this->call('GET', "/zones/{$zone}{$path}"), "Permission « {$permission} » absente du jeton.")
            : self::no('Aucune zone pour vérifier ce droit.');

        return [
            'dns' => $on('/dns_records?per_page=5', 'Zone › DNS › Edit'),
            'zone_create' => $account ? self::yes('Requiert « Zone › Zone › Edit ».') : self::no('Identifiant de compte introuvable.'),
            'ssl' => $on('/settings/ssl', 'Zone › Zone Settings › Edit'),
            'dnssec' => $on('/dnssec', 'Zone › DNS › Edit'),
            'waf' => $on('/rulesets', 'Zone › WAF › Edit'),
            'bots' => $on('/bot_management', 'Zone › Bot Management › Edit'),
            'cache_purge' => self::yes('Requiert « Zone › Cache Purge ».'),
            'turnstile' => $account ? self::probe(fn () => $this->call('GET', "/accounts/{$account}/challenges/widgets", ['per_page' => 5]), 'Permission « Compte › Turnstile › Edit » absente du jeton.') : self::no('Identifiant de compte introuvable.'),
        ];
    }

    public function inventory(): array
    {
        return ['domains' => $this->zones()];
    }

    public function accountId(): ?string
    {
        return data_get($this->connection->meta, 'account_id');
    }

    /** @return list<array{fqdn: string, id: string, status: string, nameservers: list<string>, plan: ?string}> */
    public function zones(): array
    {
        return array_map(fn ($z) => ['fqdn' => $z['name'], 'id' => $z['id'], 'status' => $z['status'], 'nameservers' => $z['name_servers'] ?? [], 'plan' => data_get($z, 'plan.name')], $this->pages('/zones', ['per_page' => 50]));
    }

    public function findZone(string $fqdn): ?array
    {
        $z = $this->call('GET', '/zones', array_filter(['name' => $fqdn, 'account.id' => $this->accountId()]))->json('result.0');

        return $z ? ['id' => $z['id'], 'status' => $z['status'], 'nameservers' => $z['name_servers'] ?? []] : null;
    }

    /** @return array{id: string, status: string, nameservers: list<string>} */
    public function createZone(string $fqdn): array
    {
        $z = $this->call('POST', '/zones', ['name' => $fqdn, 'type' => 'full', 'account' => ['id' => $this->accountId()]])->json('result');

        return ['id' => $z['id'], 'status' => $z['status'], 'nameservers' => $z['name_servers'] ?? []];
    }

    public function records(string $zoneId, string $fqdn): array
    {
        $rows = array_filter($this->pages("/zones/{$zoneId}/dns_records", ['per_page' => 100]), fn ($r) => $this->readable($r['type'], $r['name']));

        return array_values(array_map(fn ($r) => Record::make([
            'type' => $r['type'], 'name' => $r['name'], 'ttl' => $r['ttl'], 'proxied' => $r['proxied'] ?? false, 'comment' => $r['comment'] ?? null, 'remote_id' => $r['id'],
            'priority' => $r['priority'] ?? data_get($r, 'data.priority'),
            'content' => match (true) {
                $r['type'] === 'SRV' && isset($r['data']['target']) => "{$r['data']['weight']} {$r['data']['port']} {$r['data']['target']}",
                $r['type'] === 'CAA' && isset($r['data']['tag']) => "{$r['data']['flags']} {$r['data']['tag']} \"{$r['data']['value']}\"",
                default => $r['content'],
            },
        ], $fqdn), $rows));
    }

    public function stored(Record $r): Record
    {
        // Automatique (1) sous le proxy, sinon 60 à 86400 secondes acceptées.
        return $r->with(['ttl' => $r->proxied || $r->ttl === 1 ? 1 : min(86400, max(60, $r->ttl))]);
    }

    public function applyChange(string $zoneId, string $fqdn, array $change): void
    {
        $path = "/zones/{$zoneId}/dns_records";
        $id = data_get($change, 'before.remote_id');
        match ($change['op']) {
            'delete' => $this->call('DELETE', "{$path}/{$id}"),
            'update' => $this->call('PUT', "{$path}/{$id}", $this->payload((array) $change['after'], $fqdn)),
            default => $this->call('POST', $path, $this->payload((array) $change['after'], $fqdn)),
        };
    }

    /** @param array<string, mixed> $after @return array<string, mixed> */
    private function payload(array $after, string $fqdn): array
    {
        $r = Record::make($after);
        $body = ['type' => $r->type, 'name' => $r->absolute($fqdn), 'ttl' => $this->stored($r)->ttl, 'comment' => $r->comment ?? ''];
        if ($r->type === 'SRV') {
            [$weight, $port, $target] = explode(' ', $r->content);

            return $body + ['data' => ['priority' => $r->priority, 'weight' => (int) $weight, 'port' => (int) $port, 'target' => $target]];
        }
        if ($r->type === 'CAA' && preg_match('/^(\d+) (\w+) "(.*)"$/', $r->content, $m)) {
            return $body + ['data' => ['flags' => (int) $m[1], 'tag' => $m[2], 'value' => $m[3]]];
        }
        $body['content'] = $r->type === 'TXT' ? BindFile::quote($r->content) : $r->content;
        if ($r->type === 'MX') {
            $body['priority'] = $r->priority;
        }
        if ($r->canBeProxied()) {
            $body['proxied'] = $r->proxied;
        }

        return $body;
    }

    public function zoneStatus(string $zoneId): string
    {
        return (string) $this->call('GET', "/zones/{$zoneId}")->json('result.status');
    }

    public function setting(string $zoneId, string $id): mixed
    {
        return $this->call('GET', "/zones/{$zoneId}/settings/{$id}")->json('result.value');
    }

    public function setSetting(string $zoneId, string $id, mixed $value): void
    {
        $this->call('PATCH', "/zones/{$zoneId}/settings/{$id}", ['value' => $value]);
    }

    /** @return array<string, mixed> */
    public function dnssec(string $zoneId): array
    {
        return (array) $this->call('GET', "/zones/{$zoneId}/dnssec")->json('result');
    }

    /** @return array<string, mixed> */
    public function enableDnssec(string $zoneId): array
    {
        return (array) $this->call('PATCH', "/zones/{$zoneId}/dnssec", ['status' => 'active'])->json('result');
    }

    /** @return list<array<string, mixed>> */
    public function firewallRules(string $zoneId): array
    {
        try {
            return (array) $this->call('GET', "/zones/{$zoneId}/rulesets/phases/http_request_firewall_custom/entrypoint")->json('result.rules', []);
        } catch (ApiException $e) {
            if ($e->kind === 'not_found') {
                return [];
            }
            throw $e;
        }
    }

    /** Remplace la liste complète : toujours repartir des règles existantes. @param list<array<string, mixed>> $rules */
    public function setFirewallRules(string $zoneId, array $rules): void
    {
        $this->call('PUT', "/zones/{$zoneId}/rulesets/phases/http_request_firewall_custom/entrypoint", ['rules' => array_map(fn ($r) => array_intersect_key($r, array_flip(['id', 'action', 'action_parameters', 'expression', 'description', 'enabled', 'ref'])), $rules)]);
    }

    /** @return list<string> noms des jeux de règles gérés actifs */
    public function managedRulesets(string $zoneId): array
    {
        return array_values(array_map(fn ($r) => (string) $r['name'], array_filter((array) $this->call('GET', "/zones/{$zoneId}/rulesets")->json('result', []), fn ($r) => ($r['kind'] ?? '') === 'managed')));
    }

    public function purgeCache(string $zoneId): void
    {
        $this->call('POST', "/zones/{$zoneId}/purge_cache", ['purge_everything' => true]);
    }

    /** Trafic des 7 derniers jours (API GraphQL Analytics). @return list<array{date: string, requests: int, cached: int, threats: int}> */
    public function traffic(string $zoneId): array
    {
        $query = 'query($zone:String!,$since:Date!){viewer{zones(filter:{zoneTag:$zone}){httpRequests1dGroups(limit:8,filter:{date_geq:$since},orderBy:[date_ASC]){dimensions{date}sum{requests cachedRequests threats}}}}}';
        $json = $this->call('POST', '/graphql', ['query' => $query, 'variables' => ['zone' => $zoneId, 'since' => now()->subDays(7)->toDateString()]])->json();
        if (! empty($json['errors'])) {
            throw new ApiException('forbidden', 'Cloudflare : statistiques inaccessibles avec ce jeton (« Zone › Analytics › Read »).');
        }

        return array_map(fn ($g) => ['date' => $g['dimensions']['date'], 'requests' => $g['sum']['requests'], 'cached' => $g['sum']['cachedRequests'], 'threats' => $g['sum']['threats']], data_get($json, 'data.viewer.zones.0.httpRequests1dGroups', []));
    }

    /** @return array<string, mixed>|null */
    public function findWidget(string $name): ?array
    {
        foreach ($this->pages("/accounts/{$this->accountId()}/challenges/widgets", ['per_page' => 50]) as $w) {
            if ($w['name'] === $name) {
                return $w;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function widget(string $sitekey): array
    {
        return (array) $this->call('GET', "/accounts/{$this->accountId()}/challenges/widgets/{$sitekey}")->json('result');
    }

    /** @param list<string> $domains @return array<string, mixed> */
    public function createWidget(string $name, array $domains): array
    {
        return (array) $this->call('POST', "/accounts/{$this->accountId()}/challenges/widgets", ['name' => $name, 'domains' => $domains, 'mode' => 'managed'])->json('result');
    }

    /** L'ancien secret reste valide deux heures, le temps de redéployer. */
    public function rotateWidgetSecret(string $sitekey): string
    {
        return (string) $this->call('POST', "/accounts/{$this->accountId()}/challenges/widgets/{$sitekey}/rotate_secret", ['invalidate_immediately' => false])->json('result.secret');
    }

    public function deleteWidget(string $sitekey): void
    {
        $this->call('DELETE', "/accounts/{$this->accountId()}/challenges/widgets/{$sitekey}");
    }

    /** @param array<string, mixed> $query @return list<array<string, mixed>> */
    private function pages(string $path, array $query): array
    {
        $out = [];
        for ($page = 1; ; $page++) {
            $json = $this->call('GET', $path, $query + ['page' => $page])->json();
            $out = [...$out, ...($json['result'] ?? [])];
            if ($page >= (int) data_get($json, 'result_info.total_pages', 1) || $page >= 100) {
                return $out;
            }
        }
    }

    protected function detail(Response $r): string
    {
        return (string) $r->json('errors.0.message', '');
    }
}
