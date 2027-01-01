<?php

namespace App\Infrastructure\Connectors\Infomaniak;

use App\Domain\Dns\BindFile;
use App\Domain\Dns\Record;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connector;
use App\Infrastructure\Connectors\DnsProvider;
use App\Infrastructure\Connectors\Registrar;

/**
 * https://developer.infomaniak.com/docs/api — relevé le 31/12/2026.
 * L'achat (POST /2/domains/accounts/{account}/create) et les serveurs de noms
 * (PUT /2/domains/domains/{domain}/nameservers) sont bien exposés.
 * L'ajout d'un DS externe ne l'est pas : seul le DNSSEC interne Infomaniak s'active par API.
 */
final class Infomaniak extends Connector implements DnsProvider, Registrar
{
    protected const NAME = 'Infomaniak';

    public const BASE = 'https://api.infomaniak.com';

    public const LABEL = 'Infomaniak';

    public const TEXT = 'Domaines, disponibilité, serveurs de noms et zones.';

    public const HELP = 'Un jeton d’API Infomaniak avec le périmètre des domaines.';

    public const DOCS = 'https://developer.infomaniak.com/docs/api';

    public const NAMESERVERS = '/(^|\.)infomaniak\.(ch|com)\.?$/i';

    public const FIELDS = [
        'token' => ['label' => 'Jeton d’API', 'secret' => true],
        'account_id' => ['label' => 'Identifiant du compte', 'optional' => true, 'hint' => 'Utile si ton jeton donne accès à plusieurs comptes.', 'rules' => ['max:64', 'alpha_num']],
    ];

    public function test(): array
    {
        $account = $this->account();
        if (! $account) {
            $account = $this->call('GET', '/1/accounts')->json('data.0.id');
            $this->connection->meta = array_merge($this->connection->meta ?? [], ['account_id' => $account]);
        }
        $this->call('GET', '/2/domains/domains', ['per_page' => 1, 'account_id' => $account]);

        return [
            'domains' => self::yes(),
            'availability' => self::yes('Prix hors taxes, renouvellement non communiqué par l’API.'),
            'purchase' => self::yes('Paiement par compte prépayé Infomaniak.'),
            'nameservers' => self::yes(),
            'dnssec' => self::no('L’API n’accepte pas de DS externe : saisie guidée dans le Manager.'),
            'dns' => self::yes('Requiert les droits « dns » du jeton.'),
            'renewal' => self::no('Renouvellement à gérer dans le Manager.'),
        ];
    }

    public function inventory(): array
    {
        return ['domains' => $this->domains()];
    }

    private function account(): ?string
    {
        return ($id = data_get($this->connection->meta, 'account_id')) ? (string) $id : null;
    }

    public function domains(): array
    {
        $out = [];
        for ($page = 1; $page <= 100; $page++) {
            $json = $this->call('GET', '/2/domains/domains', ['per_page' => 100, 'page' => $page, 'account_id' => $this->account()])->json();
            $out = [...$out, ...array_map($this->normalize(...), $json['data'] ?? [])];
            if (count($json['data'] ?? []) < 100) {
                break;
            }
        }

        return $out;
    }

    public function domain(string $fqdn): ?array
    {
        try {
            return $this->normalize($this->call('GET', "/2/domains/domains/{$fqdn}")->json('data'));
        } catch (ApiException $e) {
            if ($e->kind === 'not_found') {
                return null;
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normalize(array $d): array
    {
        return ['fqdn' => $d['name'], 'expires_at' => $d['expires_at'] ?? null, 'auto_renew' => null, 'nameservers' => data_get($d, 'nameservers.nameservers', []), 'privacy' => data_get($d, 'options.domain_privacy')];
    }

    public function check(string $fqdn): array
    {
        $d = $this->call('POST', "/2/domains/accounts/{$this->account()}/check", ['domain' => $fqdn, 'with_option_prices' => true])->json('data');
        $period = collect(data_get($d, 'action.pricing.registration_period_prices', []))->firstWhere('period', 1) ?? [];

        return [
            'available' => (bool) $d['is_available'],
            'premium' => (bool) ($d['is_premium'] ?? false),
            'currency' => data_get($d, 'action.pricing.currency', 'EUR'),
            'first_year' => $period['amount_excl_tax'] ?? null,
            'renewal' => null,
            'privacy_price' => null,
            'taxes_included' => false,
            'tax_rate' => null,
            'note' => 'Prix hors taxes. Renouvellement et confidentialité à vérifier chez Infomaniak.',
        ];
    }

    public function order(string $fqdn, array $quote, bool $privacy): void
    {
        // amount_total_excl_tax fait échouer la commande si le prix a changé côté Infomaniak.
        $this->call('POST', "/2/domains/accounts/{$this->account()}/create", ['domain' => $fqdn, 'registration_period' => 1, 'amount_total_excl_tax' => $quote['first_year'], 'with_options' => ['domain_privacy' => $privacy, 'dns_anycast' => false, 'renewal_warranty' => false]]);
    }

    public function orderStatus(string $fqdn): string
    {
        return $this->domain($fqdn) !== null ? 'registered' : 'absent';
    }

    public function setNameservers(string $fqdn, array $nameservers): void
    {
        $this->call('PUT', "/2/domains/domains/{$fqdn}/nameservers", ['nameservers' => $nameservers, 'verify_ns_availability' => true]);
    }

    public function dsRecords(string $fqdn): array
    {
        return data_get($this->call('GET', "/2/domains/domains/{$fqdn}")->json('data'), 'options.dnssec') ? [['provider' => 'infomaniak']] : [];
    }

    public function addDs(string $fqdn, array $key): void
    {
        throw new ApiException('unsupported', 'Infomaniak : l’API ne permet pas d’ajouter un DS externe.');
    }

    public function findZone(string $fqdn): ?array
    {
        try {
            $this->call('GET', "/2/zones/{$fqdn}");

            return ['id' => $fqdn, 'status' => 'active', 'nameservers' => []];
        } catch (ApiException $e) {
            if ($e->kind === 'not_found') {
                return null;
            }
            throw $e;
        }
    }

    public function records(string $zoneId, string $fqdn): array
    {
        $out = [];
        for ($page = 1; $page <= 50; $page++) {
            $rows = $this->call('GET', "/2/zones/{$zoneId}/records", ['with' => 'records_description', 'per_page' => 100, 'page' => $page])->json('data') ?? [];
            foreach ($rows as $r) {
                if ($this->readable($r['type'], $r['source'])) {
                    $target = (string) $r['target'];
                    $priority = data_get($r, 'description.priority.value');
                    if (in_array($r['type'], ['MX', 'SRV'], true) && preg_match('/^(\d+)\s+(.+)$/', $target, $m)) {
                        [$priority, $target] = [$m[1], $m[2]];
                    }
                    $out[] = Record::make(['type' => $r['type'], 'name' => $r['source'], 'content' => $target, 'ttl' => $r['ttl'], 'priority' => $priority, 'remote_id' => $r['id']], $fqdn);
                }
            }
            if (count($rows) < 100) {
                break;
            }
        }

        return $out;
    }

    public function stored(Record $r): Record
    {
        // Pas de TTL automatique, et 60 à 86400 secondes acceptées.
        return $r->with(['ttl' => $r->ttl === 1 ? 3600 : min(86400, max(60, $r->ttl)), 'proxied' => false, 'comment' => null]);
    }

    public function applyChange(string $zoneId, string $fqdn, array $change): void
    {
        $path = "/2/zones/{$zoneId}/records";
        $id = data_get($change, 'before.remote_id');
        if ($change['op'] === 'delete') {
            $this->call('DELETE', "{$path}/{$id}");

            return;
        }
        $r = Record::make((array) $change['after']);
        $target = match ($r->type) {
            'MX', 'SRV' => $r->priority.' '.$r->content,
            'TXT' => BindFile::quote($r->content),
            default => $r->content,
        };
        $body = ['target' => $target, 'ttl' => $this->stored($r)->ttl];
        $change['op'] === 'update'
            ? $this->call('PUT', "{$path}/{$id}", $body)
            : $this->call('POST', $path, $body + ['source' => $r->name === '@' ? '.' : $r->name, 'type' => $r->type]);
    }
}
