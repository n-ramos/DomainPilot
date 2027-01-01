<?php

use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\S3\Signature;
use App\Infrastructure\Demo\Simulator;
use App\Jobs\SyncConnection;
use App\Models\AuditLog;
use App\Models\Connection;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
});

const PUT_BUCKET = '#^PUT s3\.sim\.test/#';

/** @param list<string> $keys */
function storage(array $keys = [], array $meta = []): Connection
{
    Simulator::set(['s3' => ['taken' => ['deja-pris'], 'buckets' => ['mes-fichiers' => ['created' => '2026-01-02T03:04:05Z', 'objects' => array_fill_keys($keys, ['size' => 12, 'at' => '2026-02-03T04:05:06Z'])]]]]);
    $c = connect(test()->ws, 's3');
    $c->update(['meta' => $meta]);
    (new SyncConnection($c->id))->handle();

    return $c->refresh();
}

/** Connexion vers une vraie adresse, interceptée par Http::fake. */
function real_storage(array $meta = ['region' => 'fr-par']): Connection
{
    return test()->ws->connections()->create(['provider' => 's3', 'name' => 'Réel', 'status' => 'connected', 'base_url' => 'https://s3.exemple.invalid', 'credentials' => ['access_key' => 'AKTEST', 'secret_key' => 'cle-tres-secrete'], 'meta' => $meta, 'inventory' => ['buckets' => [['name' => 'mes-fichiers', 'region' => null, 'created_at' => null]]], 'capabilities' => ['bucket_create' => ['available' => true]]]);
}

function s3_xml(string $root, string $content, int $status = 200, array $headers = [])
{
    return Http::response("<?xml version=\"1.0\"?><{$root} xmlns=\"http://s3.amazonaws.com/doc/2006-03-01/\">{$content}</{$root}>", $status, $headers);
}

// --- Signature : exemples publiés par AWS, adresses dans Signature.php ---

it('signe comme les exemples publiés par AWS', function () {
    $this->travelTo('2013-05-24T00:00:00Z');
    $aws = new Signature('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1');
    foreach (['?lifecycle' => 'fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543', '?prefix=J&max-keys=2' => '34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7'] as $query => $signature) {
        $r = $aws->sign(new PsrRequest('GET', 'https://examplebucket.s3.amazonaws.com/'.$query, ['Content-Type' => 'application/xml']));
        expect($r->getHeaderLine('Authorization'))->toBe('AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,SignedHeaders=host;x-amz-content-sha256;x-amz-date,Signature='.$signature)
            ->and($r->hasHeader('Content-Type'))->toBeFalse();
    }
    expect($aws->presign('https://examplebucket.s3.amazonaws.com/test.txt', 86400))->toBe('https://examplebucket.s3.amazonaws.com/test.txt?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Date=20130524T000000Z&X-Amz-Expires=86400&X-Amz-SignedHeaders=host&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404');
});

it('signe le port et le corps', function () {
    $s = new Signature('id', 'secret', 'fr-par');
    $r = $s->sign(new PsrRequest('PUT', 'https://s3.exemple.invalid:8443/b', ['Content-Type' => 'application/xml'], '<a/>'));
    expect($r->getHeaderLine('Authorization'))->toContain('SignedHeaders=content-type;host;')->and($r->getHeaderLine('x-amz-content-sha256'))->toBe(hash('sha256', '<a/>'));
    expect($s->presign('https://s3.exemple.invalid:8443/b/k', 60))->toStartWith('https://s3.exemple.invalid:8443/b/k?X-Amz-Algorithm');
});

// --- Connecteur ---

it('envoie des requêtes exactes et lit la réponse encodée', function () {
    Http::fake(['*' => s3_xml('ListBucketResult', '<EncodingType>url</EncodingType><IsTruncated>true</IsTruncated><NextContinuationToken>a+b/c=</NextContinuationToken><CommonPrefixes><Prefix>%C3%A9t%C3%A9+2026/sous/</Prefix></CommonPrefixes><Contents><Key>%C3%A9t%C3%A9+2026/</Key><Size>0</Size></Contents><Contents><Key>%C3%A9t%C3%A9+2026/a%2Bb.txt</Key><LastModified>2026-02-03T04:05:06Z</LastModified><Size>5000000000</Size><StorageClass>GLACIER</StorageClass></Contents>')]);
    expect(Connectors::s3(real_storage())->objects('mes-fichiers', 'été 2026/', 'x+y/z='))->toBe([
        'folders' => ['été 2026/sous/'],
        'objects' => [['key' => 'été 2026/a+b.txt', 'size' => 5000000000, 'modified_at' => '2026-02-03T04:05:06Z', 'archived' => true]],
        'next' => 'a+b/c=',
    ]);
    Http::assertSent(fn (Request $r) => $r->url() === 'https://s3.exemple.invalid/mes-fichiers?list-type=2&delimiter=%2F&encoding-type=url&max-keys=100&prefix=%C3%A9t%C3%A9%202026%2F&continuation-token=x%2By%2Fz%3D'
        && str_contains($r->header('Authorization')[0], 'Credential=AKTEST/') && str_contains($r->header('Authorization')[0], '/fr-par/s3/') && ! str_contains($r->header('Authorization')[0], 'Bearer'));
});

it('ne décode pas une clé quand le service ignore l’encodage', function () {
    Http::fake(['*' => s3_xml('ListBucketResult', '<Contents><Key>a+b%20c</Key><Size>1</Size></Contents>')]);
    expect(Connectors::s3(real_storage())->objects('mes-fichiers'))->toMatchArray(['next' => null, 'folders' => []])->objects->{0}->key->toBe('a+b%20c');
});

it('indique la région à la création, sauf là où elle est refusée', function (array $meta, string $body) {
    Http::fake(['*' => Http::response('')]);
    Connectors::s3(real_storage($meta))->createBucket('nouveau');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->url() === 'https://s3.exemple.invalid/nouveau' && $r->body() === $body && ! $r->hasHeader('x-amz-acl'));
})->with([
    'Scaleway' => [['region' => 'fr-par'], '<CreateBucketConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><LocationConstraint>fr-par</LocationConstraint></CreateBucketConfiguration>'],
    'R2' => [['region' => 'auto'], ''],
    'par défaut' => [[], ''],
]);

it('traduit les erreurs du service', function (int $status, string $content, array $headers, string $kind, string $message) {
    Http::fake(['*' => s3_xml('Error', $content, $status, $headers)]);
    try {
        Connectors::s3(real_storage())->buckets();
        $this->fail('Erreur ignorée.');
    } catch (ApiException $e) {
        expect($e->kind)->toBe($kind)->and($e->getMessage())->toContain($message)->not->toContain('cle-tres-secrete');
    }
})->with([
    'clé inconnue' => [403, '<Code>InvalidAccessKeyId</Code><Message>x</Message>', [], 'auth', 'refusés'],
    'droits' => [403, '<Code>AccessDenied</Code><Message>Access Denied cle-tres-secrete</Message>', [], 'forbidden', 'Access Denied [masqué]'],
    'redirection' => [301, '<Code>PermanentRedirect</Code>', ['x-amz-bucket-region' => 'eu-west-3'], 'invalid', 'Région attendue : eu-west-3'],
    'région' => [400, '<Code>AuthorizationHeaderMalformed</Code><Region>eu-west-1</Region>', [], 'invalid', 'Région attendue : eu-west-1'],
    'région inconnue' => [307, '', [], 'invalid', 'point d’accès incorrect.'],
]);

it('refuse une réponse qui n’est pas celle de S3', function (string $body) {
    Http::fake(['*' => Http::response($body)]);
    expect(fn () => Connectors::s3(real_storage())->buckets())->toThrow(ApiException::class, 'réponse illisible');
})->with([
    'page web' => '<html><body>Bonjour</body></html>', 'vide' => '', 'texte' => 'ok',
    'entité externe' => '<!DOCTYPE a [<!ENTITY x SYSTEM "file:///etc/passwd">]><ListAllMyBucketsResult><Buckets><Bucket><Name>&x;</Name></Bucket></Buckets></ListAllMyBucketsResult>',
]);

it('annonce ses capacités selon la clé', function () {
    $c = storage(['a.txt']);
    expect($c->capabilities['buckets']['available'])->toBeTrue()->and($c->capabilities['objects'])->toBe(['available' => true, 'note' => 'Vérifié sur « mes-fichiers » seulement.'])
        ->and($c->inventory['buckets'])->toBe([['name' => 'mes-fichiers', 'region' => null, 'created_at' => '2026-01-02T03:04:05Z']]);
    Simulator::fail('#^GET s3\.sim\.test/mes-fichiers$#', 403);
    (new SyncConnection($c->id))->handle();
    expect($c->refresh()->capabilities['objects'])->toBe(['available' => false, 'note' => 'Lecture refusée sur « mes-fichiers ».']);
    Simulator::set(['s3/buckets' => []]);
    (new SyncConnection($c->id))->handle();
    expect($c->refresh()->can('objects'))->toBeFalse();
});

it('accepte une clé limitée à un bucket, sans jamais lister les autres', function () {
    $c = storage(['a.txt']);
    Simulator::fail('#^GET s3\.sim\.test/$#', 403, 99);
    (new SyncConnection($c->id))->handle();
    expect($c->refresh()->status)->toBe('error')->and($c->last_error)->toContain('limitée à un bucket');
    $c->update(['meta' => ['bucket' => 'mes-fichiers']]);
    (new SyncConnection($c->id))->handle();
    expect($c->refresh()->status)->toBe('connected')->and($c->can('bucket_create'))->toBeFalse()->and(array_column($c->inventory['buckets'], 'name'))->toBe(['mes-fichiers']);
    as_user($this->user)->post("/stockage/{$c->id}", ['name' => 'nouveau'])->assertStatus(422);
    expect(Simulator::log(PUT_BUCKET))->toBe([]);
});

it('signale une panne du service comme telle', function () {
    $c = storage();
    Simulator::fail('#^GET s3\.sim\.test/$#', 500);
    expect(fn () => Connectors::s3($c)->test())->toThrow(ApiException::class, 'momentanément indisponible');
});

it('vérifie le formulaire de connexion', function (array $data, string $field) {
    as_user($this->user)->post('/connexions', $data + ['provider' => 's3', 'name' => 'S3', 'base_url' => 'https://s3.sim.test', 'access_key' => 'sim-token', 'secret_key' => 'sim-token'])->assertSessionHasErrors($field);
})->with([
    'sans HTTPS' => [['base_url' => 'http://s3.sim.test'], 'base_url'], 'avec un chemin' => [['base_url' => 'https://s3.sim.test/mon-bucket'], 'base_url'],
    'région' => [['region' => 'fr par'], 'region'], 'clé' => [['access_key' => 'a/b'], 'access_key'], 'secret' => [['secret_key' => ''], 'secret_key'], 'bucket' => [['bucket' => 'a/b'], 'bucket'],
]);

it('range les clés au chiffré et le reste en clair', function () {
    as_user($this->user)->post('/connexions', ['provider' => 's3', 'name' => 'S3', 'base_url' => 'https://s3.sim.test/', 'region' => 'fr-par', 'access_key' => 'sim-token', 'secret_key' => 'secret-s3', 'bucket' => ''])->assertSessionHasNoErrors();
    $c = Connection::sole();
    expect($c->status)->toBe('connected')->and($c->meta)->toBe(['region' => 'fr-par'])->and($c->credentials)->toBe(['access_key' => 'sim-token', 'secret_key' => 'secret-s3'])->and($c->getRawOriginal('credentials'))->not->toContain('secret-s3');
});

// --- Écran ---

it('montre les stockages et leurs buckets, sans secret', function () {
    as_user($this->user)->get('/stockage')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('storage/Index')->has('storages', 0));
    $c = storage([], ['region' => 'fr-par']);
    connect($this->ws, 'gandi');
    as_user($this->user)->get('/stockage')->assertDontSee('sim-token')->assertInertia(fn (AssertableInertia $p) => $p->has('storages', 1)->where('storages.0.id', $c->id)->where('storages.0.region', 'fr-par')->where('storages.0.can_create', true)->where('storages.0.buckets.0.name', 'mes-fichiers'));
    $c->update(['status' => 'disconnected']);
    as_user($this->user)->get('/stockage')->assertInertia(fn (AssertableInertia $p) => $p->has('storages', 0));
    as_user($this->user)->get("/stockage/{$c->id}/mes-fichiers")->assertNotFound();
});

it('parcourt un bucket par dossier, page par page', function () {
    $c = storage(['racine.txt', ...array_map(fn ($n) => sprintf('photos/%03d.jpg', $n), range(1, 130)), 'photos/été/a b+c.txt']);
    as_user($this->user)->get("/stockage/{$c->id}/mes-fichiers?prefixe=photos%2F")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('storage/Show')->where('bucket', 'mes-fichiers')->where('prefix', 'photos/')->where('storage', ['id' => $c->id, 'name' => 'S3']));
    as_user($this->user)->getJson("/stockage/{$c->id}/mes-fichiers/objets")->assertOk()->assertJson(['folders' => ['photos/'], 'next' => null])->assertJsonPath('objects.0.key', 'racine.txt')->assertJsonPath('objects.0.size', 12);
    $first = as_user($this->user)->getJson("/stockage/{$c->id}/mes-fichiers/objets?prefixe=photos%2F")->assertJsonCount(100, 'objects')->json('next');
    as_user($this->user)->getJson("/stockage/{$c->id}/mes-fichiers/objets?prefixe=photos%2F&suite={$first}")->assertJsonCount(30, 'objects')->assertJsonPath('folders', ['photos/été/'])->assertJsonPath('next', null);
    Simulator::fail('#^GET s3\.sim\.test/mes-fichiers$#', 'timeout');
    as_user($this->user)->getJson("/stockage/{$c->id}/mes-fichiers/objets")->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, 'ne répond pas'));
});

it('télécharge par une adresse signée de cinq minutes, jamais enregistrée', function (string $key, string $path) {
    $c = storage([$key]);
    $r = as_user($this->user)->get("/stockage/{$c->id}/mes-fichiers/telecharger?objet=".rawurlencode($key))->assertRedirect();
    expect($r->headers->get('Location'))->toStartWith("https://s3.sim.test/mes-fichiers/{$path}?response-content-disposition=attachment&X-Amz-Algorithm=")->toContain('&X-Amz-Expires=300&')->toMatch('/&X-Amz-Signature=[0-9a-f]{64}$/')
        ->and($r->headers->get('Cache-Control'))->toContain('no-store')
        ->and(AuditLog::query()->get()->toJson().$c->refresh()->toJson())->not->toContain('X-Amz');
})->with([
    'simple' => ['a.txt', 'a.txt'], 'espaces, accents et signes' => ['été 2026/a b+c&d%20#?.pdf', '%C3%A9t%C3%A9%202026/a%20b%2Bc%26d%2520%23%3F.pdf'],
    'espace final' => ['dossier/nom ', 'dossier/nom%20'], 'barre double' => ['a//b', 'a//b'],
]);

it('explique un téléchargement impossible', function (string $key, string $message) {
    $c = storage(['a.txt']);
    as_user($this->user)->getJson("/stockage/{$c->id}/mes-fichiers/telecharger?objet=".rawurlencode($key))->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, $message));
})->with(['absent' => ['b.txt', 'introuvable'], 'chemin réécrit par le navigateur' => ['x/../../autre/a.txt', 'ne peut pas télécharger']]);

it('ferme le stockage aux autres', function () {
    $c = storage(['a.txt']);
    $paths = fn (Connection $c, string $b = 'mes-fichiers') => ["/stockage/{$c->id}/{$b}", "/stockage/{$c->id}/{$b}/objets", "/stockage/{$c->id}/{$b}/telecharger?objet=a.txt"];
    $gandi = connect($this->ws, 'gandi');
    $gandi->update(['inventory' => ['buckets' => [['name' => 'mes-fichiers']]]]);
    $stranger = owner();
    $sent = count(Simulator::log());
    foreach ([[$stranger, $c, 'mes-fichiers'], [$this->user, $gandi, 'mes-fichiers'], [$this->user, $c, 'inconnu']] as [$user, $on, $bucket]) {
        foreach ($paths($on, $bucket) as $path) {
            as_user($user)->get($path)->assertNotFound();
        }
    }
    as_user($stranger)->post("/stockage/{$c->id}", ['name' => 'nouveau'])->assertNotFound();
    as_user($this->user)->post("/stockage/{$gandi->id}", ['name' => 'nouveau'])->assertNotFound();
    foreach (['/stockage', ...$paths($c)] as $path) {
        as_user(member($this->ws))->get($path)->assertForbidden();
    }
    as_user(member($this->ws))->post("/stockage/{$c->id}", ['name' => 'nouveau'])->assertForbidden();
    expect(Simulator::log())->toHaveCount($sent);
});

it('demande une identité confirmée avant de créer', function () {
    $c = storage();
    as_user($this->user, false)->post("/stockage/{$c->id}", ['name' => 'nouveau'])->assertRedirect(route('password.confirm'));
    expect(Simulator::log(PUT_BUCKET))->toBe([]);
});

// --- Création ---

it('crée un bucket, relit la liste et le note au journal', function () {
    $c = storage([], ['region' => 'fr-par']);
    as_user($this->user)->post("/stockage/{$c->id}", ['name' => 'nouveau'])->assertSessionHasNoErrors()->assertRedirect();
    expect(Simulator::log(PUT_BUCKET))->toHaveCount(1)->and(array_column($c->refresh()->inventory['buckets'], 'name'))->toBe(['mes-fichiers', 'nouveau'])
        ->and(AuditLog::where('action', 'bucket.created')->sole()->after)->toBe(['bucket' => 'nouveau', 'region' => 'fr-par']);
});

it('refuse un nom contraire aux règles S3 avant tout appel', function (string $name) {
    $c = storage();
    $sent = count(Simulator::log());
    as_user($this->user)->post("/stockage/{$c->id}", ['name' => $name])->assertSessionHasErrors('name');
    expect(Simulator::log())->toHaveCount($sent);
})->with(['ab', str_repeat('a', 64), 'Majuscule', 'sous_tiret', '-debut', 'fin-', 'deux..points', '192.168.5.4', 'xn--nom', 'sthree-nom', 'amzn-s3-demo-nom', 'nom-s3alias', 'nom--ol-s3', 'nom.mrap', 'nom--x-s3', 'nom--table-s3', 'nom-an', 'a/b', '']);

it('n’envoie rien quand la création est déjà exclue', function () {
    $c = storage();
    as_user($this->user)->post("/stockage/{$c->id}", ['name' => 'mes-fichiers'])->assertSessionHasErrors(['name' => 'Ce bucket existe déjà dans cette connexion.']);
    Simulator::fail('#^GET s3\.sim\.test/$#', 'timeout');
    as_user($this->user)->post("/stockage/{$c->id}", ['name' => 'nouveau'])->assertSessionHasErrors('name');
    $lock = Cache::lock("bucket:{$c->id}:nouveau", 60);
    $lock->get();
    as_user($this->user)->post("/stockage/{$c->id}", ['name' => 'nouveau'])->assertStatus(409);
    expect(Simulator::log(PUT_BUCKET))->toBe([]);
});

it('rend le refus du service sur le champ', function () {
    $c = storage();
    as_user($this->user)->post("/stockage/{$c->id}", ['name' => 'deja-pris'])->assertSessionHasErrors('name');
    expect(AuditLog::where('action', 'like', 'bucket.%')->count())->toBe(0);
});

it('ne rejoue jamais une création au résultat inconnu', function (int|string $how, string $action, string $level) {
    $c = storage();
    Simulator::fail(PUT_BUCKET, $how);
    as_user($this->user)->post("/stockage/{$c->id}", ['name' => 'nouveau'])->assertSessionHasNoErrors()->assertRedirect();
    $log = AuditLog::where('action', 'like', 'bucket.%')->sole();
    expect(Simulator::log(PUT_BUCKET))->toHaveCount(1)->and($log->action)->toBe($action)->and($log->level)->toBe($level);
})->with(['réponse perdue, bucket créé' => ['lost', 'bucket.created', 'info'], 'jamais reçue' => ['timeout', 'bucket.uncertain', 'warning'], 'panne' => [500, 'bucket.uncertain', 'warning']]);
