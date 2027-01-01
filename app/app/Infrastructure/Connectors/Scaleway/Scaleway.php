<?php

namespace App\Infrastructure\Connectors\Scaleway;

use App\Domain\Dns\BindFile;
use App\Domain\Dns\Record;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connector;
use App\Infrastructure\Connectors\DnsProvider;
use App\Infrastructure\Connectors\Registrar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * https://www.scaleway.com/en/developers/api/domains-and-dns/ et /registrar-api/ — relevé le 01/01/2027.
 * Formats exacts : scaleway-sdk-go (api/domain/v2beta1) et les échanges réels enregistrés
 * dans les tests du fournisseur Terraform officiel (internal/services/domain/testdata).
 */
final class Scaleway extends Connector implements DnsProvider, Registrar
{
    protected const NAME = 'Scaleway';

    public const BASE = 'https://api.scaleway.com/domain/v2beta1';

    public const LABEL = 'Scaleway';

    public const TEXT = 'Domaines, prix, serveurs de noms, DNSSEC et zones DNS.';

    public const HELP = 'La clé secrète d’une clé d’API Scaleway, liée à une application IAM qui n’a que le droit « DomainsDNSFullAccess » (ou « DomainsDNSReadOnly » pour lire seulement).';

    public const DOCS = 'https://www.scaleway.com/en/developers/api/domains-and-dns/';

    public const OWNER = true;

    public const NAMESERVERS = '/(^|\.)dom\.scw\.cloud\.?$/i';

    public const FIELDS = [
        'token' => ['label' => 'Clé secrète', 'secret' => true],
        'project_id' => ['label' => 'Identifiant du projet', 'hint' => 'Projet Scaleway où ranger les domaines commandés. Il se trouve dans ses réglages.', 'rules' => ['uuid']],
    ];

    private const ALGORITHMS = [8 => 'rsasha256', 10 => 'rsasha512', 13 => 'ecdsap256sha256', 14 => 'ecdsap384sha384', 15 => 'ed25519', 16 => 'ed448'];

    /** Réponses qui varient selon le visiteur : hors du modèle commun, donc jamais réécrites. */
    private const DYNAMIC = ['geo_ip_config' => 1, 'http_service_config' => 1, 'weighted_config' => 1, 'view_config' => 1];

    protected function http(): PendingRequest
    {
        return Http::baseUrl($this->base())->withHeaders(['X-Auth-Token' => $this->token()])->acceptJson()->asJson()
            ->timeout(20)->connectTimeout(5)->withUserAgent('DomainPilot/1.0')->withoutRedirecting();
    }

    /** « invalid argument(s) » seul n'aide pas : le champ refusé et sa raison sont dans « details ». */
    protected function detail(Response $r): string
    {
        return trim(parent::detail($r).' '.implode(' ', array_filter((array) $r->json('details.0'), 'is_string')));
    }

    public function test(): array
    {
        $this->call('GET', '/domains', ['page_size' => 1]);

        return [
            'domains' => self::yes(),
            'availability' => self::yes('Prix hors taxes. L’API ne signale pas les noms premium.'),
            'purchase' => $this->contact() ? self::yes('Débite le moyen de paiement du compte Scaleway.') : self::no('Renseigne le titulaire dans la connexion pour commander.'),
            'nameservers' => self::yes('Requiert le droit DomainsDNSFullAccess.'),
            'dnssec' => self::yes('Selon l’extension. Requiert le droit DomainsDNSFullAccess.'),
            'dns' => self::probe(fn () => $this->call('GET', '/dns-zones', ['domain' => '', 'page_size' => 1]), 'Lecture des zones refusée à cette clé.'),
            'renewal' => self::yes('Renouvellement automatique lisible, à activer chez Scaleway : il est coupé après une commande.'),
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

    /** @param array<string, mixed> $query @return list<array<string, mixed>> */
    private function all(string $path, string $key, array $query = []): array
    {
        $out = [];
        for ($page = 1; $page <= 100; $page++) {
            $json = $this->call('GET', $path, $query + ['page' => $page, 'page_size' => 100])->json();
            $out = [...$out, ...$json[$key]];
            if ($json[$key] === [] || count($out) >= $json['total_count']) {
                break;
            }
        }

        return $out;
    }

    public function domains(): array
    {
        // La liste ne donne pas les serveurs de noms : ils viennent des zones, lues en une fois.
        $zones = collect($this->all('/dns-zones', 'dns_zones', ['domain' => '']))->groupBy('domain');

        return array_map(
            fn (array $d) => $this->normalize($d + ['dns_zones' => $zones->get($d['domain'])?->all() ?? []]),
            $this->all('/domains', 'domains', ['is_external' => 'false']), // un domaine externe est enregistré ailleurs
        );
    }

    public function domain(string $fqdn): ?array
    {
        $d = $this->fetch($fqdn);

        return $d === null ? null : $this->normalize($d);
    }

    /** @return array<string, mixed>|null */
    private function fetch(string $fqdn): ?array
    {
        try {
            $d = $this->call('GET', "/domains/{$fqdn}")->json();
        } catch (ApiException $e) {
            if ($e->kind === 'not_found') {
                return null;
            }
            throw $e;
        }

        return ($d['is_external'] ?? false) ? null : $d;
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normalize(array $d): array
    {
        $published = data_get($d, 'owner_contact.whois_opt_in');

        return [
            'fqdn' => $d['domain'],
            'expires_at' => $d['expired_at'] ?? null,
            'auto_renew' => match ($d['auto_renew_status'] ?? '') {
                'enabled', 'enabling' => true,
                'disabled', 'disabling' => false,
                default => null,
            },
            'nameservers' => array_map(fn (string $n) => rtrim($n, '.'), collect($d['dns_zones'] ?? [])->firstWhere('subdomain', '')['ns'] ?? []),
            'privacy' => $published === null ? null : ! $published,
        ];
    }

    public function check(string $fqdn): array
    {
        $json = $this->call('GET', '/search-domains', ['domains' => $fqdn, 'strict_search' => 'true'])->json();
        $d = collect($json['available_domains'] ?? [])->firstWhere('domain', $fqdn);
        // Certaines extensions s'achètent pour deux ans au moins (.ai) : le prix d'une seule année n'existe pas.
        $yearly = (int) data_get($d, 'tld.duration_in_years_min', 1) <= 1;
        $price = function (string $action) use ($d, $yearly): ?float {
            $p = data_get($d, "tld.offers.{$action}.price");

            return $yearly && $p ? (round(($p['units'] ?? 0) + ($p['nanos'] ?? 0) / 1e9, 2) ?: null) : null;
        };

        return [
            'available' => $d['available'] ?? null,
            'premium' => false,
            'currency' => data_get($d, 'tld.offers.create.price.currency_code', 'EUR'),
            'first_year' => $price('create'),
            'renewal' => $price('renew'),
            'privacy_price' => null,
            'taxes_included' => false,
            'tax_rate' => null,
            'note' => $yearly ? 'Prix hors taxes. L’API ne signale pas les noms premium ; confidentialité selon l’extension.' : 'Extension vendue pour plusieurs années : à commander chez Scaleway.',
        ];
    }

    public function order(string $fqdn, array $quote, bool $privacy): void
    {
        $o = $this->contact() ?? throw new ApiException('invalid', 'Scaleway : aucun titulaire renseigné dans la connexion.');
        $company = ($o['type'] ?? '') === 'company';
        $owner = [
            'legal_form' => $company ? 'corporate' : 'individual', 'firstname' => $o['given'] ?? '', 'lastname' => $o['family'] ?? '', 'company_name' => $o['orgname'] ?? '',
            'email' => $o['email'] ?? '', 'phone_number' => $o['phone'] ?? '', 'address_line_1' => $o['streetaddr'] ?? '', 'zip' => $o['zip'] ?? '', 'city' => $o['city'] ?? '', 'country' => $o['country'] ?? '',
            'lang' => 'fr_FR', 'resale' => false, 'whois_opt_in' => ! $privacy,
        ];
        if (! $company && str_ends_with($fqdn, '.fr')) {
            $owner['extension_fr'] = ['mode' => 'individual', 'individual_info' => ['whois_opt_in' => ! $privacy]];
        }
        try {
            $check = $this->call('POST', '/check-contacts-compatibility', ['domains' => [$fqdn], 'owner_contact' => $owner])->json();
        } catch (ApiException $e) {
            throw $e->transient() ? new ApiException($e->kind, 'Scaleway : contrôle du titulaire sans réponse. Aucune commande envoyée, nouvel essai prévu.', $e->retryAfter, $e->status, sent: false) : $e;
        }
        if (($check['compatible'] ?? false) !== true) {
            throw new ApiException('invalid', trim('Scaleway : titulaire refusé pour cette extension, aucune commande envoyée. '.data_get($check, 'owner_check_result.error_message')));
        }
        $this->call('POST', '/buy-domains', ['domains' => [$fqdn], 'duration_in_years' => 1, 'project_id' => data_get($this->connection->meta, 'project_id'), 'owner_contact' => $owner]);
    }

    public function orderStatus(string $fqdn): string
    {
        $status = $this->fetch($fqdn)['status'] ?? null;
        if ($status !== null && ! in_array($status, ['creating', 'create_error', 'xfering', 'xfer_error', 'status_unknown'], true)) {
            return 'registered';
        }
        // La fiche n'existe pas encore pendant la commande : seule la tâche la plus récente en parle.
        $task = collect($this->all('/tasks', 'tasks', ['domain' => $fqdn, 'types' => 'create_domain']))
            ->filter(fn (array $t) => $t['type'] === 'create_domain' && in_array($fqdn, explode(',', (string) $t['domain']), true))
            ->sortByDesc('started_at')->first()['status'] ?? null;

        return match (true) {
            $task === 'error', $task === null && $status === 'create_error' => 'failed',
            ! in_array($task, [null, 'success'], true), $status !== null => 'pending',
            default => 'absent',
        };
    }

    public function setNameservers(string $fqdn, array $nameservers): void
    {
        $this->call('PUT', "/dns-zones/{$fqdn}/nameservers", ['ns' => array_map(fn (string $n) => ['name' => $n, 'ip' => []], $nameservers)]);
    }

    public function dsRecords(string $fqdn): array
    {
        $dnssec = $this->call('GET', "/domains/{$fqdn}")->json('dnssec') ?? [];
        $ds = array_map(fn (array $d) => [
            'key_id' => $d['key_id'] ?? null,
            'algorithm' => $d['algorithm'] ?? null,
            'public_key' => data_get($d, 'public_key.key') ?? data_get($d, 'digest.public_key.key'), // absente une fois le DS publié
        ], $dnssec['ds_records'] ?? []);

        // Actif sans détail : un DS est publié, changer les serveurs de noms couperait le domaine.
        return $ds !== [] || ! in_array($dnssec['status'] ?? '', ['enabling', 'enabled', 'disabling'], true) ? $ds : [['key_id' => null, 'algorithm' => null, 'public_key' => null]];
    }

    public function addDs(string $fqdn, array $key): void
    {
        $number = (int) $key['algorithm'];
        $algorithm = self::ALGORITHMS[$number] ?? throw new ApiException('unsupported', "Scaleway : algorithme DNSSEC {$number} non pris en charge.");
        $id = self::keyTag((int) ($key['flags'] ?? 257), $number, $key['public_key']);
        $known = array_column($this->dsRecords($fqdn), 'key_id');
        if (in_array($id, $known, true)) {
            return;
        }
        if ($known !== []) {
            throw new ApiException('conflict', 'Scaleway : DNSSEC est déjà actif avec une autre clé. Désactive-le chez Scaleway, puis reprends.');
        }
        $this->call('POST', "/domains/{$fqdn}/enable-dnssec", ['ds_record' => ['key_id' => $id, 'algorithm' => $algorithm, 'public_key' => ['key' => $key['public_key']]]]);
    }

    /** RFC 4034, annexe B. */
    private static function keyTag(int $flags, int $algorithm, string $publicKey): int
    {
        $sum = 0;
        foreach (str_split(pack('nCC', $flags, 3, $algorithm).base64_decode($publicKey)) as $i => $byte) {
            $sum += $i % 2 ? ord($byte) : ord($byte) << 8;
        }

        return ($sum + ($sum >> 16)) & 0xFFFF;
    }

    public function findZone(string $fqdn): ?array
    {
        $zone = $this->call('GET', '/dns-zones', ['domain' => '', 'dns_zones' => $fqdn])->json('dns_zones.0');

        // « pending » suit chaque écriture : la zone reste utilisable.
        return $zone ? ['id' => $fqdn, 'status' => 'active', 'nameservers' => $zone['ns'] ?? []] : null;
    }

    public function records(string $zoneId, string $fqdn): array
    {
        $rows = array_filter($this->all("/dns-zones/{$zoneId}/records", 'records', ['name' => '', 'type' => 'unknown', 'order_by' => 'name_asc']), fn (array $r) => $this->readable($r['type'], $r['name'], array_filter(array_intersect_key($r, array_flip(['geo_ip_config', 'http_service_config', 'weighted_config', 'view_config']))) === []));

        return array_values(array_map(function (array $r) use ($fqdn): Record {
            $value = (string) $r['data'];
            $priority = null;
            if (in_array($r['type'], ['MX', 'SRV'], true)) {
                [$priority, $value] = explode(' ', $value, 2);
            }
            if ($r['type'] === 'CAA') {
                $value = (string) preg_replace('/^(\d+ \w+) ([^"].*)$/', '$1 "$2"', $value);
            }

            return Record::make(['type' => $r['type'], 'name' => $r['name'], 'content' => $r['type'] === 'TXT' ? self::text($value) : $value, 'ttl' => $r['ttl'], 'priority' => $priority, 'comment' => $r['comment'] ?? null, 'remote_id' => $r['id']], $fqdn);
        }, $rows));
    }

    /** Scaleway n'échappe que les guillemets à la lecture, pas les barres obliques inverses. Revient au format attendu par Record. */
    private static function text(string $v): string
    {
        $inner = (string) preg_replace('/(?<!\\\\)" "/', '', str_starts_with($v, '"') ? substr($v, 1, -1) : $v);

        return BindFile::quote(str_replace('\\"', '"', $inner));
    }

    public function stored(Record $r): Record
    {
        // Pas de TTL automatique : 3600 est la valeur par défaut des outils Scaleway.
        return $r->with(['ttl' => $r->ttl === 1 ? 3600 : $r->ttl, 'proxied' => false]);
    }

    public function applyChange(string $zoneId, string $fqdn, array $change): void
    {
        $path = "/dns-zones/{$zoneId}/records";
        $id = (string) data_get($change, 'before.remote_id');
        if ($change['op'] !== 'create') {
            $row = $this->call('GET', $path, ['name' => '', 'type' => 'unknown', 'id' => $id])->json('records.0') ?? [];
            if ($id === '' || ($row['id'] ?? null) !== $id) {
                throw new ApiException('conflict', 'Scaleway : entrée introuvable, la zone a changé. Relis-la avant de continuer.');
            }
            if (array_filter(array_intersect_key($row, self::DYNAMIC)) !== []) {
                throw new ApiException('unsupported', 'Scaleway : cette entrée répond selon le visiteur (géographie, poids, vue ou état du service). Modifie-la chez Scaleway.');
            }
        }
        $records = $change['after'] === null ? [] : [$this->toRow(Record::make($change['after']))];
        $this->call('PATCH', $path, [
            'changes' => [match ($change['op']) {
                'create' => ['add' => ['records' => $records]],
                'update' => ['set' => ['id' => $id, 'records' => $records]],
                default => ['delete' => ['id' => $id]],
            }],
            'return_all_records' => false,
            'disallow_new_zone_creation' => true, // sinon une sous-zone naîtrait en silence
        ]);
    }

    /** @return array<string, mixed> */
    private function toRow(Record $r): array
    {
        $target = rtrim($r->content, '.').'.'; // sans point final, Scaleway ajoute la zone

        return [
            'name' => $r->name === '@' ? '' : $r->name,
            'type' => $r->type,
            'data' => match ($r->type) {
                'CNAME', 'NS' => $target,
                'MX', 'SRV' => ((int) $r->priority).' '.$target,
                'TXT' => '"'.addcslashes($r->content, '"\\').'"',
                default => $r->content,
            },
            'ttl' => $this->stored($r)->ttl,
            'comment' => $r->comment,
        ];
    }
}
