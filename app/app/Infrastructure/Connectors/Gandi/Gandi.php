<?php

namespace App\Infrastructure\Connectors\Gandi;

use App\Domain\Dns\BindFile;
use App\Domain\Dns\Record;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connector;
use App\Infrastructure\Connectors\DnsProvider;
use App\Infrastructure\Connectors\Registrar;

/** https://api.gandi.net/docs/domains/ et /docs/livedns/ — relevé le 31/12/2026. */
final class Gandi extends Connector implements DnsProvider, Registrar
{
    protected const NAME = 'Gandi';

    public const BASE = 'https://api.gandi.net/v5';

    public const LABEL = 'Gandi';

    public const TEXT = 'Domaines, prix, serveurs de noms, DNSSEC et LiveDNS.';

    public const HELP = 'Un jeton d’accès personnel Gandi, limité à ton organisation et aux droits de gestion des domaines.';

    public const DOCS = 'https://api.gandi.net/docs/domains/';

    public const OWNER = true;

    public const SHARED_TTL = true;

    public const NAMESERVERS = '/(^|\.)gandi\.net\.?$/i';

    public const FIELDS = [
        'token' => ['label' => 'Jeton d’API', 'secret' => true],
        'sharing_id' => ['label' => 'Identifiant de l’organisation', 'optional' => true, 'hint' => 'Le « sharing_id » Gandi, si tu gères plusieurs organisations.'],
    ];

    public function test(): array
    {
        $this->call('GET', '/domain/domains', ['per_page' => 1]);

        return [
            'domains' => self::yes(),
            'availability' => self::yes(),
            'purchase' => $this->contact() ? self::yes('Débite le compte prépayé Gandi.') : self::no('Renseigne le titulaire dans la connexion pour commander.'),
            'nameservers' => self::yes('Requiert la permission de gestion technique du domaine.'),
            'dnssec' => self::yes(),
            'dns' => self::probe(fn () => $this->call('GET', '/livedns/domains', ['per_page' => 1]), 'Permission LiveDNS absente du jeton.'),
            'renewal' => self::yes('Renouvellement automatique lisible, renouvellement payant à faire chez Gandi.'),
        ];
    }

    public function inventory(): array
    {
        return ['domains' => $this->domains()];
    }

    /** @return array<string, mixed>|null */
    private function contact(): ?array
    {
        return data_get($this->connection->credentials, 'owner');
    }

    /** @return array<string, string> */
    private function sharing(): array
    {
        return array_filter(['sharing_id' => (string) data_get($this->connection->meta, 'sharing_id')]);
    }

    public function domains(): array
    {
        $out = [];
        for ($page = 1; $page <= 100; $page++) {
            $rows = $this->call('GET', '/domain/domains', ['per_page' => 100, 'page' => $page] + $this->sharing())->json();
            $out = [...$out, ...array_map($this->normalize(...), $rows)];
            if (count($rows) < 100) {
                break;
            }
        }

        return $out;
    }

    public function domain(string $fqdn): ?array
    {
        try {
            return $this->normalize($this->call('GET', "/domain/domains/{$fqdn}")->json());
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
        return [
            'fqdn' => $d['fqdn'],
            'expires_at' => data_get($d, 'dates.registry_ends_at'),
            'auto_renew' => is_array($d['autorenew'] ?? null) ? data_get($d, 'autorenew.enabled') : ($d['autorenew'] ?? null),
            'nameservers' => $d['nameservers'] ?? data_get($d, 'nameserver.hosts') ?? [],
            'privacy' => data_get($d, 'contacts.owner.data_obfuscated'),
        ];
    }

    public function check(string $fqdn): array
    {
        $json = $this->call('GET', '/domain/check?'.http_build_query(['name' => $fqdn, 'currency' => 'EUR', 'country' => 'FR'] + $this->sharing()).'&processes=create&processes=renew')->json();
        $by = collect($json['products'] ?? [])->keyBy('process');
        $price = fn (?array $p, string $key) => collect(data_get($p, 'prices', []))->first(fn ($x) => ($x['min_duration'] ?? 1) <= 1 && ($x['duration_unit'] ?? 'y') === 'y')[$key] ?? null;
        $create = $by->get('create') ?? collect($json['products'] ?? [])->first(fn ($p) => ! isset($p['process']) || $p['process'] === 'create');
        $status = (string) data_get($create, 'status', 'error_unknown');
        $renew = $by->get('renew');

        return [
            'available' => match (true) {
                $status === 'available' => true,
                str_starts_with($status, 'error') || $status === 'pending' => null,
                default => false,
            },
            'premium' => $status === 'unavailable_premium',
            'currency' => $json['currency'] ?? 'EUR',
            'first_year' => $price($create, 'price_after_taxes'),
            // Le prix de renouvellement suit la remise éventuelle ; à défaut, le prix normal de création.
            'renewal' => $price($renew, 'normal_price_after_taxes') ?? $price($renew, 'price_after_taxes'),
            'privacy_price' => 0.0,
            'taxes_included' => true,
            'tax_rate' => data_get($create, 'taxes.0.rate') ?? data_get($json, 'taxes.0.rate'),
            'note' => 'Confidentialité incluse, selon les règles de l’extension et le statut du titulaire.',
        ];
    }

    public function order(string $fqdn, array $quote, bool $privacy): void
    {
        $owner = $this->contact() ?? throw new ApiException('invalid', 'Gandi : aucun titulaire renseigné dans la connexion.');
        $query = $this->sharing() ? '?'.http_build_query($this->sharing()) : '';
        $body = ['fqdn' => $fqdn, 'duration' => 1, 'currency' => $quote['currency'], 'mailbox_optin' => false, 'owner' => ['data_obfuscated' => $privacy, 'mail_obfuscated' => $privacy] + $owner];
        // Contrôle à blanc prévu par l'API avant la commande réelle.
        try {
            $dry = $this->call('POST', '/domain/domains'.$query, $body, ['Dry-Run' => '1'])->json();
        } catch (ApiException $e) {
            throw $e->transient() ? new ApiException($e->kind, 'Gandi : contrôle préalable sans réponse. Aucune commande envoyée, nouvel essai prévu.', $e->retryAfter, $e->status, sent: false) : $e;
        }
        if (($dry['status'] ?? 'success') !== 'success') {
            throw new ApiException('invalid', 'Gandi : commande refusée au contrôle préalable. '.data_get($dry, 'errors.0.description', ''));
        }
        $this->call('POST', '/domain/domains'.$query, $body);
    }

    public function orderStatus(string $fqdn): string
    {
        if ($this->domain($fqdn) !== null) {
            return 'registered';
        }
        try {
            $r = $this->call('GET', "/domain/domains/{$fqdn}/createstatus");

            return $r->status() === 303 ? 'registered' : ($r->json('step') === 'ERROR' ? 'failed' : 'pending');
        } catch (ApiException $e) {
            if ($e->kind === 'not_found') {
                return 'absent';
            }
            throw $e;
        }
    }

    public function setNameservers(string $fqdn, array $nameservers): void
    {
        $this->call('PUT', "/domain/domains/{$fqdn}/nameservers", ['nameservers' => $nameservers]);
    }

    public function dsRecords(string $fqdn): array
    {
        return (array) $this->call('GET', "/domain/domains/{$fqdn}/dnskeys")->json();
    }

    public function addDs(string $fqdn, array $key): void
    {
        $this->call('POST', "/domain/domains/{$fqdn}/dnskeys", ['algorithm' => (int) $key['algorithm'], 'type' => ((int) ($key['flags'] ?? 257)) === 256 ? 'zsk' : 'ksk', 'public_key' => $key['public_key']]);
    }

    public function findZone(string $fqdn): ?array
    {
        try {
            $this->call('GET', "/livedns/domains/{$fqdn}");

            return ['id' => $fqdn, 'status' => 'active', 'nameservers' => (array) $this->call('GET', "/livedns/domains/{$fqdn}/nameservers")->json()];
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
            $sets = $this->call('GET', "/livedns/domains/{$zoneId}/records", ['per_page' => 100, 'page' => $page])->json();
            foreach ($sets as $set) {
                if (! $this->readable($set['rrset_type'], $set['rrset_name'])) {
                    continue;
                }
                foreach ($set['rrset_values'] as $value) {
                    $out[] = $this->fromRrset($set, $value, $fqdn);
                }
            }
            if (count($sets) < 100) {
                break;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $set */
    private function fromRrset(array $set, string $value, string $fqdn): Record
    {
        $type = $set['rrset_type'];
        $priority = null;
        if (in_array($type, ['MX', 'SRV'], true)) {
            [$priority, $value] = explode(' ', $value, 2);
        }
        if (in_array($type, ['CNAME', 'MX', 'NS', 'SRV'], true) && ! str_ends_with($value, '.')) {
            $value .= '.'.$fqdn; // LiveDNS renvoie les cibles relatives sans point final.
        }

        return Record::make(['type' => $type, 'name' => $set['rrset_name'], 'content' => $value, 'ttl' => $set['rrset_ttl'], 'priority' => $priority], $fqdn);
    }

    public function stored(Record $r): Record
    {
        return $r->with(['ttl' => max(300, $r->ttl), 'proxied' => false, 'comment' => null]);
    }

    /** LiveDNS travaille par jeu (nom + type) : on relit le jeu, puis on le réécrit en une fois, sans jamais retirer une valeur entre-temps. */
    public function applyChange(string $zoneId, string $fqdn, array $change): void
    {
        $sets = [];
        foreach (['before', 'after'] as $side) {
            if ($change[$side] !== null) {
                $r = Record::make($change[$side]);
                $sets["/livedns/domains/{$zoneId}/records/".rawurlencode($r->name)."/{$r->type}"][$side] = $r;
            }
        }
        foreach ($sets as $path => $sides) {
            $keys = array_map(fn (Record $r) => $r->key(), $sides);
            $any = array_values($sides)[0];
            $values = [];
            $ttl = 300;
            try {
                $set = $this->call('GET', $path)->json();
                $ttl = $set['rrset_ttl'] ?? $any->ttl;
                $values = array_filter($set['rrset_values'], fn ($v) => ! in_array($this->fromRrset(['rrset_name' => $any->name, 'rrset_type' => $any->type, 'rrset_ttl' => 300], $v, $fqdn)->key(), $keys, true));
            } catch (ApiException $e) {
                if ($e->kind !== 'not_found') {
                    throw $e;
                }
            }
            if (isset($sides['after'])) {
                $values[] = $this->toValue($sides['after']);
                $ttl = $sides['after']->ttl;
            }
            $values === []
                ? $this->call('DELETE', $path)
                : $this->call('PUT', $path, ['rrset_values' => array_values($values), 'rrset_ttl' => max(300, (int) $ttl)]);
        }
    }

    private function toValue(Record $r): string
    {
        return match ($r->type) {
            'CNAME', 'NS' => $r->content.'.',
            'MX', 'SRV' => $r->priority.' '.rtrim($r->content, '.').'.',
            'TXT' => BindFile::quote($r->content),
            default => $r->content,
        };
    }
}
