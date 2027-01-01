<?php

namespace App\Infrastructure\Connectors\Hostinger;

use App\Domain\Dns\Record;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connector;
use App\Infrastructure\Connectors\DnsProvider;
use App\Infrastructure\Connectors\Registrar;

/**
 * https://developers.hostinger.com et https://github.com/hostinger/api (openapi.json 11.2.0) — relevé le 01/01/2027.
 * Montants en centimes, hors taxes. Les listes lues ici ne sont pas paginées. 90 requêtes par minute, tous appels confondus.
 */
final class Hostinger extends Connector implements DnsProvider, Registrar
{
    protected const NAME = 'Hostinger';

    public const BASE = 'https://developers.hostinger.com';

    public const LABEL = 'Hostinger';

    public const TEXT = 'Domaines, prix, serveurs de noms et zones.';

    public const HELP = 'Un jeton créé dans hPanel, page API du profil. Il a tous les droits de ton compte : donne-lui une date d’expiration.';

    public const DOCS = 'https://developers.hostinger.com';

    public const SHARED_TTL = true;

    public const NAMESERVERS = '/(^|\.)dns-parking\.com\.?$/i';

    public const FIELDS = [
        'token' => ['label' => 'Jeton d’API', 'secret' => true],
    ];

    public function test(): array
    {
        $this->portfolio();

        return [
            'domains' => self::yes(),
            'availability' => self::yes('Prix hors taxes. Celui d’un nom premium n’est pas communiqué.'),
            'purchase' => self::probe(fn () => $this->paymentMethod(), 'Aucun moyen de paiement par défaut valide dans hPanel.') + ['note' => 'Débite le moyen de paiement par défaut. Un profil WHOIS par défaut est requis pour l’extension.'],
            'nameservers' => self::yes(),
            'dnssec' => self::no('L’API ne gère pas les DS : saisie guidée dans hPanel.'),
            'dns' => self::yes(),
            'renewal' => self::no('L’API ne relie pas un abonnement à son domaine : renouvellement à gérer dans hPanel.'),
        ];
    }

    public function inventory(): array
    {
        return ['domains' => $this->domains()];
    }

    /** @return list<array<string, mixed>> sans les domaines offerts non réclamés, dont le nom est vide */
    private function portfolio(): array
    {
        return array_values(array_filter((array) $this->call('GET', '/api/domains/v1/portfolio')->json(), fn ($d) => ($d['domain'] ?? null) !== null));
    }

    public function domains(): array
    {
        // La liste ne donne ni serveurs de noms ni confidentialité. Une fiche par domaine épuiserait le quota : domain() les lit.
        return array_values(array_map(
            fn (array $d) => ['fqdn' => $d['domain'], 'expires_at' => $d['expires_at'] ?? null, 'auto_renew' => null, 'nameservers' => [], 'privacy' => null],
            array_filter($this->portfolio(), fn (array $d) => in_array($d['status'], ['active', 'expired', 'suspended'], true)),
        ));
    }

    public function domain(string $fqdn): ?array
    {
        try {
            $d = $this->call('GET', "/api/domains/v1/portfolio/{$fqdn}")->json();
        } catch (ApiException $e) {
            if ($e->kind === 'not_found') {
                return null;
            }
            throw $e;
        }

        return ['fqdn' => $d['domain'], 'expires_at' => $d['expires_at'] ?? null, 'auto_renew' => null, 'nameservers' => array_values(array_filter($d['name_servers'] ?? [])), 'privacy' => $d['is_privacy_protected'] ?? null];
    }

    public function check(string $fqdn): array
    {
        [$label, $tld] = explode('.', $fqdn, 2);
        $found = collect($this->call('POST', '/api/domains/v1/availability', ['domain' => $label, 'tlds' => [$tld]])->json())->firstWhere('domain', $fqdn);
        $premium = (bool) ($found['is_premium'] ?? false);
        // Le catalogue ne connaît que le tarif courant de l'extension.
        $price = ($found['is_available'] ?? false) && ! $premium ? $this->price($tld) : null;
        $amount = fn (string $key) => isset($price[$key]) ? $price[$key] / 100 : null;

        return [
            'available' => $found['is_available'] ?? null,
            'premium' => $premium,
            'currency' => $price['currency'] ?? 'EUR',
            'first_year' => $amount('first_period_price'),
            'renewal' => $amount('price'),
            'privacy_price' => null,
            'taxes_included' => false,
            'tax_rate' => null,
            'note' => trim('Prix hors taxes. Confidentialité à vérifier dans hPanel. '.($found['restriction'] ?? '')),
            'item_id' => $price['id'] ?? null,
        ];
    }

    /** Tarif d'un an de l'extension exacte. Null si le catalogue en propose plusieurs : lequel serait débité n'est pas documenté. @return array<string, mixed>|null */
    private function price(string $tld): ?array
    {
        // « .COM* » ramène aussi .COMPANY et .COM.BR.
        $prices = collect($this->call('GET', '/api/billing/v1/catalog', ['category' => 'DOMAIN', 'name' => '.'.strtoupper($tld).'*'])->json())
            ->filter(fn ($i) => preg_match('/^\.'.preg_quote($tld, '/').'(\s|$)(?!.*(transfer|renew))/i', $i['name']) === 1)
            ->flatMap(fn ($i) => $i['prices'])
            ->filter(fn ($p) => $p['period'] === 1 && $p['period_unit'] === 'year');

        return $prices->count() === 1 ? $prices->first() : null;
    }

    private function paymentMethod(): int
    {
        return collect($this->call('GET', '/api/billing/v1/payment-methods')->json())
            ->first(fn ($p) => $p['is_default'] && ! $p['is_expired'] && ! $p['is_suspended'])['id']
            ?? throw new ApiException('invalid', 'Hostinger : aucun moyen de paiement par défaut valide. Vérifie-le dans hPanel.');
    }

    public function order(string $fqdn, array $quote, bool $privacy): void
    {
        $tld = explode('.', $fqdn, 2)[1];
        try {
            $item = $quote['item_id'] ?? throw new ApiException('invalid', 'Hostinger : article du catalogue inconnu.');
            $payment = $this->paymentMethod();
            // Sans profil complet, le domaine serait payé mais pas enregistré.
            $contact = collect($this->call('GET', '/api/domains/v1/whois', ['tld' => $tld])->json())->firstWhere('is_default', true)['id']
                ?? throw new ApiException('invalid', "Hostinger : aucun profil WHOIS par défaut pour .{$tld}. Crée-le dans hPanel.");
        } catch (ApiException $e) {
            throw new ApiException($e->kind, $e->getMessage().' Aucune commande envoyée.', $e->retryAfter, $e->status, sent: false);
        }
        // L'API n'accepte ni prix maximal ni choix de confidentialité : le prix vient d'être relu par PurchaseDomain.
        $this->call('POST', '/api/domains/v1/portfolio', ['domain' => $fqdn, 'item_id' => $item, 'payment_method_id' => $payment, 'domain_contacts' => array_fill_keys(['owner_id', 'admin_id', 'billing_id', 'tech_id'], $contact)]);
    }

    public function orderStatus(string $fqdn): string
    {
        // Seule la liste montre un domaine payé mais pas encore enregistré.
        return match (collect($this->portfolio())->firstWhere('domain', $fqdn)['status'] ?? 'deleted') {
            'active', 'expired', 'suspended' => 'registered',
            'deleted' => 'absent',
            // « failed » laisserait une nouvelle opération commander et payer une seconde fois.
            'pending_setup', 'failed' => throw new ApiException('conflict', "Hostinger : {$fqdn} est sur ton compte mais son enregistrement n’a pas abouti. Termine-le dans hPanel, puis reprends. Aucune nouvelle commande ne sera envoyée."),
            default => 'pending',
        };
    }

    public function setNameservers(string $fqdn, array $nameservers): void
    {
        if (count($nameservers) < 2 || count($nameservers) > 4) {
            throw new ApiException('invalid', 'Hostinger : de deux à quatre serveurs de noms sont attendus.');
        }
        $keys = array_map(fn (int $i) => 'ns'.$i, range(1, count($nameservers)));
        $this->call('PUT', "/api/domains/v1/portfolio/{$fqdn}/nameservers", array_combine($keys, $nameservers));
    }

    /**
     * L'API ne lit pas les DS. Elle dit en revanche si la zone en service publie des clés DNSSEC : sans clé, aucun DS
     * ne peut valider, et changer les serveurs de noms ne casse rien. Une réponse non concluante bloque.
     */
    public function dsRecords(string $fqdn): array
    {
        try {
            $r = $this->call('GET', "/api/dns/v1/propagation/{$fqdn}/DNSKEY")->json();
        } catch (ApiException $e) {
            throw $e->kind === 'not_found' ? $this->unknownDnssec() : $e;
        }
        $points = collect($r['vantage_points'] ?? []);
        $keys = collect(data_get($r, 'authoritative.nameservers'))->concat($points)->pluck('records')->flatten()->filter()->unique();
        if ($keys->isEmpty() && ! $points->contains('is_propagated', true)) {
            throw $this->unknownDnssec();
        }

        return $keys->map(fn (string $key) => ['dnskey' => $key])->values()->all();
    }

    private function unknownDnssec(): ApiException
    {
        return new ApiException('server', 'Hostinger : état DNSSEC du domaine non vérifiable pour le moment.');
    }

    public function addDs(string $fqdn, array $key): void
    {
        throw new ApiException('unsupported', 'Hostinger : l’API ne permet pas d’ajouter un DS externe.');
    }

    public function findZone(string $fqdn): ?array
    {
        try {
            $this->call('GET', "/api/dns/v1/zones/{$fqdn}");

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
        foreach ($this->call('GET', "/api/dns/v1/zones/{$zoneId}")->json() as $set) {
            foreach ($set['records'] as $value) {
                // désactivée : non publiée
                if (! ($value['is_disabled'] ?? false) && $this->readable($set['type'], $set['name'])) {
                    $out[] = $this->fromSet($set, $value['content'], $fqdn);
                }
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $set */
    private function fromSet(array $set, string $content, string $fqdn): Record
    {
        $priority = null;
        if (in_array($set['type'], ['MX', 'SRV'], true) && preg_match('/^(\d+)\s+(.+)$/', $content, $m)) {
            [, $priority, $content] = $m;
        }

        return Record::make(['type' => $set['type'], 'name' => $set['name'], 'content' => $content, 'ttl' => $set['ttl'], 'priority' => $priority], $fqdn);
    }

    public function stored(Record $r): Record
    {
        // Pas de TTL automatique. Bornes non documentées : une valeur refusée remonte en erreur.
        return $r->with(['ttl' => $r->ttl === 1 ? 14400 : $r->ttl, 'proxied' => false, 'comment' => null]);
    }

    /** Une valeur à la fois : ces appels gardent les autres valeurs du même nom et du même type, contrairement au PUT de zone, déprécié. */
    public function applyChange(string $zoneId, string $fqdn, array $change): void
    {
        $path = "/api/dns/v1/zones/{$zoneId}";
        $before = $change['before'] === null ? null : Record::make($change['before']);
        $after = $change['after'] === null ? null : $this->stored(Record::make($change['after']));
        $id = fn (Record $r) => ['name' => $r->name, 'type' => $r->type];
        if ($before && $after && $id($before) === $id($after)) {
            $this->call('PATCH', "{$path}/records", $id($after) + ['content' => $this->current($path, $fqdn, $before), 'new_content' => $this->toValue($after), 'ttl' => $after->ttl]);

            return;
        }
        if ($before) {
            // Sans « content », tout le jeu serait supprimé.
            $this->call('DELETE', $path, ['filters' => [$id($before) + ['content' => $this->current($path, $fqdn, $before)]]]);
        }
        if ($after) {
            $this->call('POST', "{$path}/records", $id($after) + ['content' => $this->toValue($after), 'ttl' => $after->ttl]);
        }
    }

    /** Valeur exacte affichée par Hostinger, qui sert à désigner l'entrée. */
    private function current(string $path, string $fqdn, Record $r): string
    {
        foreach ($this->call('GET', $path)->json() as $set) {
            foreach ($set['type'] === $r->type ? $set['records'] : [] as $value) {
                if ($this->fromSet($set, $value['content'], $fqdn)->key() === $r->key()) {
                    return $value['content'];
                }
            }
        }
        throw new ApiException('not_found', "Hostinger : l’entrée {$r->type} {$r->name} n’existe plus. Relis la zone.");
    }

    private function toValue(Record $r): string
    {
        return match ($r->type) {
            'CNAME', 'NS' => $r->content.'.',
            'MX', 'SRV' => $r->priority.' '.rtrim($r->content, '.').'.',
            default => $r->content,
        };
    }
}
