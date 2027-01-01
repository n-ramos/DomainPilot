<?php

namespace App\Infrastructure\Connectors\S3;

use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connector;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;

/**
 * https://docs.aws.amazon.com/AmazonS3/latest/API/ — ListBuckets, ListObjectsV2, CreateBucket, relevés le 01/01/2027.
 * Cloudflare R2 : https://developers.cloudflare.com/r2/api/s3/api/ — Scaleway : https://www.scaleway.com/en/docs/object-storage/
 * Adressage par chemin uniquement : accepté par tous, et compatible avec un nom de bucket contenant un point.
 * Aucune suppression, aucun envoi de fichier, aucun accès public.
 */
final class S3 extends Connector
{
    protected const NAME = 'S3';

    public const LABEL = 'Stockage S3';

    public const TEXT = 'Buckets AWS, Scaleway, Cloudflare R2, OVHcloud, MinIO ou autre service compatible S3.';

    public const HELP = 'Une paire de clés S3 en lecture suffit pour parcourir et télécharger. Ajoute la création de bucket si tu veux en créer d’ici.';

    public const DOCS = 'https://docs.aws.amazon.com/AmazonS3/latest/API/';

    public const ICON = 'storage';

    public const FIELDS = [
        'base_url' => ['label' => 'Point d’accès', 'type' => 'url', 'placeholder' => 'https://s3.fr-par.scw.cloud', 'hint' => 'Sans le nom du bucket.', 'rules' => ['url:https', 'max:200', 'regex:#^https://[^/?\#]+/?$#i']],
        'region' => ['label' => 'Région', 'optional' => true, 'placeholder' => 'fr-par', 'hint' => 'eu-west-3 chez AWS, fr-par chez Scaleway, auto chez Cloudflare R2. Vide : us-east-1.', 'rules' => ['max:40', 'regex:/^[a-z0-9-]+$/']],
        'access_key' => ['label' => 'Identifiant de clé', 'secret' => true, 'rules' => ['max:200', 'regex:#^[^\s/]+$#']],
        'secret_key' => ['label' => 'Clé secrète', 'secret' => true],
        'bucket' => ['label' => 'Bucket', 'optional' => true, 'hint' => 'Seulement si la clé est limitée à un bucket et ne peut pas lister les autres.', 'rules' => ['regex:/^[A-Za-z0-9][A-Za-z0-9._-]{1,253}[A-Za-z0-9]$/']],
    ];

    /** Règles de nommage AWS, les plus strictes des services visés. */
    public const BUCKET_NAME = '/^(?!xn--|sthree-|amzn-s3-demo-)(?!\d+\.\d+\.\d+\.\d+$)(?!.*\.\.)(?!.*(?:-s3alias|--ol-s3|\.mrap|--x-s3|--table-s3|-an)$)[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D';

    private const PAGE = 100;

    /** Durée de l'adresse de téléchargement : 5 minutes, pour tolérer une horloge décalée. */
    private const DOWNLOAD_SECONDS = 300;

    private function region(): string
    {
        return data_get($this->connection->meta, 'region') ?: 'us-east-1';
    }

    private function signature(): Signature
    {
        return new Signature((string) data_get($this->connection->credentials, 'access_key'), (string) data_get($this->connection->credentials, 'secret_key'), $this->region());
    }

    /** Sans « Bearer » ni JSON : la signature dépend de chaque requête, voir call(). */
    protected function http(): PendingRequest
    {
        return Http::baseUrl($this->base())->timeout(20)->connectTimeout(5)->withUserAgent('DomainPilot/1.0')->withoutRedirecting();
    }

    protected function call(string $method, string $path, array|string $data = [], array $headers = []): Response
    {
        // Les paramètres sont placés dans l'adresse ici : ce qui est signé est exactement ce qui part.
        [$path, $body] = is_string($data) ? [$path, $data] : [$path.($data === [] ? '' : '?'.http_build_query($data, '', '&', PHP_QUERY_RFC3986)), ''];
        $signed = $this->signature()->sign(new Request($method, $this->base().$path, $headers + ['Content-Type' => 'application/xml'], $body))->withoutHeader('Host');
        $r = parent::call($method, $path, $body === '' ? [] : $body, array_map(fn (array $v) => $v[0], $signed->getHeaders()));

        // Redirection jamais suivie : le bucket est dans une autre région.
        return $r->status() < 300 ? $r : throw $this->error($r);
    }

    public function test(): array
    {
        $bucket = (string) data_get($this->connection->meta, 'bucket');
        if ($bucket !== '') {
            $this->objects($bucket, limit: 1);

            return [
                'buckets' => self::no("Connexion limitée au bucket « {$bucket} »."),
                'objects' => self::yes('Le téléchargement est vérifié au premier fichier.'),
                'bucket_create' => self::no('La création demande une clé qui liste tous les buckets.'),
            ];
        }
        try {
            $list = $this->buckets();
        } catch (ApiException $e) {
            throw $e->kind === 'forbidden' ? new ApiException('forbidden', $e->getMessage().' Si la clé est limitée à un bucket, indique-le dans la connexion.', status: $e->status) : $e;
        }
        $first = $list[0]['name'] ?? null;

        return [
            'buckets' => self::yes(),
            'objects' => $first === null ? self::no('Aucun bucket à lire pour le moment.') : self::probe(fn () => $this->objects($first, limit: 1), "Lecture refusée sur « {$first} ».") + ['note' => "Vérifié sur « {$first} » seulement."],
            'bucket_create' => self::yes('Droit vérifié à la première création.'),
        ];
    }

    /** @return array{buckets: list<array{name: string, region: ?string, created_at: ?string}>} */
    public function inventory(): array
    {
        $bucket = (string) data_get($this->connection->meta, 'bucket');

        return ['buckets' => $bucket !== '' ? [['name' => $bucket, 'region' => null, 'created_at' => null]] : $this->buckets()];
    }

    /**
     * ponytail: liste non paginée, refusée par AWS au-delà de 10 000 buckets. Passer à max-buckets si ce cas se présente.
     *
     * @return list<array{name: string, region: ?string, created_at: ?string}>
     */
    public function buckets(): array
    {
        $out = [];
        foreach ($this->read($this->call('GET', '/'), 'ListAllMyBucketsResult')->Buckets->Bucket ?? [] as $b) {
            $out[] = ['name' => (string) $b->Name, 'region' => (string) $b->BucketRegion ?: null, 'created_at' => (string) $b->CreationDate ?: null];
        }

        return $out;
    }

    /** Un niveau de dossiers, page par page. @return array{folders: list<string>, objects: list<array{key: string, size: int, modified_at: string, archived: bool}>, next: ?string} */
    public function objects(string $bucket, string $prefix = '', ?string $token = null, int $limit = self::PAGE): array
    {
        $x = $this->read($this->call('GET', '/'.rawurlencode($bucket), array_filter(['list-type' => '2', 'delimiter' => '/', 'encoding-type' => 'url', 'max-keys' => (string) $limit, 'prefix' => $prefix, 'continuation-token' => $token], fn (?string $v) => $v !== null && $v !== '')), 'ListBucketResult');
        // Encodé à la demande, pour les caractères que XML ne sait pas écrire. Un service qui ignore l'option ne renvoie pas EncodingType.
        $decode = fn (SimpleXMLElement $v): string => (string) $x->EncodingType === 'url' ? urldecode((string) $v) : (string) $v;
        $folders = $objects = [];
        foreach ($x->CommonPrefixes as $p) {
            $folders[] = $decode($p->Prefix);
        }
        foreach ($x->Contents as $o) {
            // L'objet vide qui matérialise le dossier ouvert n'est pas un fichier.
            if (($key = $decode($o->Key)) !== $prefix) {
                $objects[] = ['key' => $key, 'size' => (int) $o->Size, 'modified_at' => (string) $o->LastModified, 'archived' => in_array((string) $o->StorageClass, ['GLACIER', 'DEEP_ARCHIVE'], true)];
            }
        }

        return ['folders' => $folders, 'objects' => $objects, 'next' => (string) $x->IsTruncated === 'true' ? ((string) $x->NextContinuationToken ?: null) : null];
    }

    /** Un seul envoi, sans ACL : un bucket est privé par défaut. Un délai dépassé remonte tel quel. */
    public function createBucket(string $name): void
    {
        $region = $this->region();
        // us-east-1 refuse d'être nommée ; « auto » est la région unique de Cloudflare R2.
        $this->call('PUT', '/'.rawurlencode($name), in_array($region, ['us-east-1', 'auto'], true) ? [] : '<CreateBucketConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><LocationConstraint>'.$region.'</LocationConstraint></CreateBucketConfiguration>');
    }

    /** Adresse temporaire, après avoir vérifié que l'objet est lisible. À ne jamais journaliser. */
    public function downloadUrl(string $bucket, string $key): string
    {
        if (array_intersect(explode('/', $key), ['.', '..']) !== []) {
            throw new ApiException('unsupported', 'Un navigateur ne peut pas télécharger un fichier dont le chemin contient « . » ou « .. ».');
        }
        $path = '/'.rawurlencode($bucket).'/'.implode('/', array_map(rawurlencode(...), explode('/', $key)));
        $this->call('HEAD', $path);

        return $this->signature()->presign($this->base().$path.'?response-content-disposition=attachment', self::DOWNLOAD_SECONDS);
    }

    protected function error(Response $r): ApiException
    {
        $x = self::xml($r->body());
        $region = preg_replace('/[^a-z0-9-]/', '', (string) $x?->Region ?: $r->header('x-amz-bucket-region'));

        return match (true) {
            in_array((string) $x?->Code, ['InvalidAccessKeyId', 'SignatureDoesNotMatch'], true) => new ApiException('auth', 'S3 : identifiant de clé ou clé secrète refusés.', status: $r->status()),
            in_array((string) $x?->Code, ['BucketAlreadyExists', 'BucketAlreadyOwnedByYou'], true) => new ApiException('conflict', 'Ce nom est déjà pris. Il doit être unique chez ton fournisseur, tous clients confondus.', status: $r->status()),
            $r->redirect() || (string) $x?->Code === 'AuthorizationHeaderMalformed' => new ApiException('invalid', 'S3 : région ou point d’accès incorrect.'.($region ? " Région attendue : {$region}. Ajoute une connexion pour cette région." : ''), status: $r->status()),
            $r->status() === 404 && $x?->getName() !== 'Error' && $r->body() !== '' => new ApiException('not_found', 'S3 : rien ne répond à cette adresse. Vérifie le point d’accès et la région.', status: 404),
            default => parent::error($r),
        };
    }

    protected function detail(Response $r): string
    {
        return (string) self::xml($r->body())?->Message ?: parent::detail($r);
    }

    private function read(Response $r, string $root): SimpleXMLElement
    {
        $x = self::xml($r->body());

        return $x?->getName() === $root ? $x : throw new ApiException('invalid', 'S3 : réponse illisible. Vérifie le point d’accès.');
    }

    /** Aucune entité : S3 n'envoie jamais de DOCTYPE. */
    private static function xml(string $body): ?SimpleXMLElement
    {
        $x = $body === '' || stripos($body, '<!DOCTYPE') !== false ? false : simplexml_load_string($body, options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return $x === false ? null : $x;
    }
}
