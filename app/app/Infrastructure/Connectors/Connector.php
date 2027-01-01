<?php

namespace App\Infrastructure\Connectors;

use App\Domain\Dns\Record;
use App\Models\Connection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

abstract class Connector
{
    protected const NAME = '';

    public const BASE = '';

    public const LABEL = '';

    /** Carte « Ajouter une connexion ». */
    public const TEXT = '';

    /** Où trouver la clé et quels droits lui donner. */
    public const HELP = '';

    public const DOCS = '';

    /** globe | cloud | server | mail | search | storage */
    public const ICON = 'globe';

    /** Plusieurs connexions possibles dans un même espace. */
    public const MANY = true;

    /** Le formulaire demande le titulaire, nécessaire pour commander. */
    public const OWNER = false;

    /**
     * Expression reconnaissant les serveurs de noms d'un registrar qui héberge aussi la zone.
     * Laisser null pour Cloudflare : ses zones sont reliées par leur identifiant, et seraient détachées à tort.
     *
     * @var ?non-empty-string
     */
    public const NAMESERVERS = null;

    /**
     * Champs du formulaire. « secret » : chiffré dans credentials. « base_url » : colonne dédiée. Le reste : meta.
     *
     * @var array<string, array{label: string, secret?: bool, optional?: bool, type?: string, hint?: string, placeholder?: string, rules?: list<string>}>
     */
    public const FIELDS = [];

    /** Vocabulaire commun des capacités renvoyées par test(). */
    public const CAPABILITIES = [
        'domains' => 'Domaines', 'availability' => 'Prix et disponibilité', 'purchase' => 'Commande', 'nameservers' => 'Serveurs de noms',
        'dnssec' => 'DNSSEC', 'dns' => 'Zones DNS', 'renewal' => 'Renouvellement', 'zone_create' => 'Création de zone', 'ssl' => 'HTTPS et réglages de zone',
        'waf' => 'WAF', 'bots' => 'Anti-bot', 'cache_purge' => 'Vidage du cache', 'turnstile' => 'Turnstile', 'projects' => 'Projets',
        'servers' => 'Serveurs distants', 'deployments' => 'Déploiements', 'environment' => 'Variables', 'keys' => 'Clés d’envoi', 'send' => 'Envoi',
        'search_console' => 'Statistiques et sitemaps', 'site_verification' => 'Vérification de site',
        'buckets' => 'Liste des buckets', 'objects' => 'Contenu des buckets', 'bucket_create' => 'Création de bucket',
    ];

    public function __construct(public readonly Connection $connection) {}

    /** Vérifie l'accès sans rien écrire et renvoie les capacités constatées. @return array<string, array{available: bool, note?: string}> */
    abstract public function test(): array;

    /** Inventaire distant en lecture seule, relevé juste après test(). @return array<string, mixed> */
    abstract public function inventory(): array;

    /** Ce que l'écran Connexions affiche. Les règles restent au serveur. @return array<string, mixed> */
    final public static function describe(): array
    {
        $fields = array_map(fn (string $key, array $f) => ['key' => $key] + array_diff_key($f, ['rules' => 1]), array_keys(static::FIELDS), static::FIELDS);

        return ['label' => static::LABEL, 'text' => static::TEXT, 'help' => static::HELP, 'docs' => static::DOCS, 'icon' => static::ICON, 'many' => static::MANY, 'owner' => static::OWNER, 'fields' => $fields];
    }

    /** Un secret laissé vide à la modification garde sa valeur. @return array<string, list<string>> */
    final public static function rules(bool $updating): array
    {
        return array_map(function (array $f) use ($updating): array {
            $secret = $f['secret'] ?? false;

            return [($f['optional'] ?? false) || ($updating && $secret) ? 'nullable' : 'required', 'string', ...($f['rules'] ?? [$secret ? 'max:2000' : 'max:64'])];
        }, static::FIELDS);
    }

    /** @var list<string> */
    private array $unread = [];

    /** @return list<string> */
    final public function unread(): array
    {
        return array_values(array_unique($this->unread));
    }

    /** À appeler pour chaque entrée lue par records() : note celles que DomainPilot ne sait pas représenter. Le SOA appartient à l'hébergeur. */
    final protected function readable(string $type, string $name, bool $plain = true): bool
    {
        $known = in_array($type, Record::TYPES, true);
        if ((! $known || ! $plain) && $type !== 'SOA') {
            $this->unread[] = $type.' '.($name === '' ? '@' : $name).($plain ? '' : ' (réponse variable)');
        }

        return $known;
    }

    protected function base(): string
    {
        return rtrim($this->connection->base_url ?: static::BASE, '/');
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl($this->base())->withToken($this->token())->acceptJson()->asJson()
            ->timeout(20)->connectTimeout(5)->withUserAgent('DomainPilot/1.0')->withoutRedirecting();
    }

    protected function token(): string
    {
        return (string) data_get($this->connection->credentials, 'token');
    }

    /** @param array<string, mixed>|string $data un texte part tel quel @param array<string, string> $headers */
    protected function call(string $method, string $path, array|string $data = [], array $headers = []): Response
    {
        try {
            $request = $this->http()->withHeaders($headers);
            $options = $data === [] ? [] : [is_string($data) ? 'body' : ($method === 'GET' ? 'query' : 'json') => $data];
            $response = $request->send($method, $path, $options);
        } catch (ConnectionException) {
            throw new ApiException('timeout', static::NAME.' ne répond pas. Le résultat de la demande est inconnu.');
        }
        if ($response->failed()) {
            throw $this->error($response);
        }
        // Page d'un proxy ou d'un portail à la place de l'API : sans cela, une liste vide ou une erreur PHP.
        if (str_contains($response->header('Content-Type'), 'text/html')) {
            throw new ApiException('server', static::NAME.' a renvoyé une page web au lieu d’une réponse d’API. Vérifie l’adresse, puis réessaie.', null, $response->status());
        }

        return $response;
    }

    protected function error(Response $r): ApiException
    {
        $status = $r->status();
        // Une panne peut recopier la requête reçue, variables d'application comprises : son texte n'est pas montré.
        $detail = $status >= 500 ? '' : $this->clean($this->detail($r));
        $retry = $r->header('Retry-After');
        [$kind, $text] = match (true) {
            $status === 401 => ['auth', 'clé refusée ou expirée.'],
            $status === 403 => ['forbidden', 'droits insuffisants pour cette action.'],
            $status === 404 => ['not_found', 'ressource introuvable.'],
            $status === 409 => ['conflict', 'conflit avec une ressource existante.'],
            $status === 429 => ['rate_limited', 'limite de requêtes atteinte.'],
            $status >= 500 => ['server', 'service momentanément indisponible.'],
            default => ['invalid', 'demande refusée.'],
        };

        return new ApiException($kind, static::NAME.' : '.$text.($detail !== '' ? ' '.$detail : ''), is_numeric($retry) ? (int) $retry : ($status === 429 ? 60 : null), $status);
    }

    protected function detail(Response $r): string
    {
        return (string) ($r->json('message') ?? $r->json('error.description') ?? $r->json('errors.0.message') ?? '');
    }

    /** Aucun secret ne doit ressortir par un message d'erreur. */
    private function clean(string $text): string
    {
        foreach (array_filter([...array_values($this->connection->credentials ?? []), config('domainpilot.resend.admin_key')], 'is_string') as $secret) {
            if (strlen($secret) > 5) {
                $text = str_replace($secret, '[masqué]', $text);
            }
        }

        return mb_substr(trim(strip_tags($text)), 0, 300);
    }

    /** @return array{available: bool, note?: string} */
    protected static function yes(string $note = ''): array
    {
        return $note === '' ? ['available' => true] : ['available' => true, 'note' => $note];
    }

    /** @return array{available: bool, note?: string} */
    protected static function no(string $note): array
    {
        return ['available' => false, 'note' => $note];
    }

    /** @param callable(): mixed $probe @return array{available: bool, note?: string} */
    protected static function probe(callable $probe, string $denied): array
    {
        try {
            $probe();

            return self::yes();
        } catch (ApiException $e) {
            return $e->transient() ? self::no('Non vérifiable pour le moment.') : self::no($denied);
        }
    }
}
