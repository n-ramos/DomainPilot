<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\S3\S3;
use App\Jobs\SyncConnection;
use App\Models\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Buckets compatibles S3. Aucune suppression, aucun envoi de fichier, aucun accès public : volontaire. */
class StorageController extends Controller
{
    public function index(): Response
    {
        $list = $this->workspace()->connections()->where('provider', 's3')->where('status', '!=', 'disconnected')->orderBy('name')->get();

        return Inertia::render('storage/Index', ['storages' => $list->map(fn (Connection $c) => [
            'id' => $c->id, 'name' => $c->name, 'url' => $c->base_url, 'region' => data_get($c->meta, 'region'), 'status' => $c->status, 'error' => $c->last_error, 'synced_at' => $c->last_synced_at,
            'buckets' => data_get($c->inventory, 'buckets', []), 'can_create' => $c->can('bucket_create'),
        ])]);
    }

    public function show(Request $request, Connection $connection, string $bucket): Response
    {
        $this->known($connection, $bucket);

        return Inertia::render('storage/Show', ['storage' => ['id' => $connection->id, 'name' => $connection->name], 'bucket' => $bucket, 'prefix' => $this->location($request)['prefixe'] ?? '']);
    }

    /** Contenu d'un dossier, lu à la demande. */
    public function objects(Request $request, Connection $connection, string $bucket): JsonResponse
    {
        $this->known($connection, $bucket);
        $data = $this->location($request);

        return response()->json(Connectors::s3($connection)->objects($bucket, $data['prefixe'] ?? '', $data['suite'] ?? null));
    }

    /** L'adresse signée vaut un accès : elle ne figure que dans cette redirection. */
    public function download(Request $request, Connection $connection, string $bucket): RedirectResponse
    {
        $this->known($connection, $bucket);
        $key = $request->validate(['objet' => ['required', 'string', 'max:1024']])['objet'];

        return redirect()->away(Connectors::s3($connection)->downloadUrl($bucket, $key))->withHeaders(['Cache-Control' => 'no-store, private']);
    }

    public function store(Request $request, Connection $connection): RedirectResponse
    {
        abort_unless($connection->provider === 's3', 404);
        $name = $request->validate(['name' => ['bail', 'required', 'string', 'regex:'.S3::BUCKET_NAME]], ['name.regex' => 'De 3 à 63 caractères : minuscules, chiffres, points et tirets, avec une lettre ou un chiffre au début et à la fin. Certains préfixes et suffixes sont réservés.'])['name'];
        abort_unless($connection->can('bucket_create'), 422, 'Cette connexion ne permet pas de créer un bucket.');
        $lock = Cache::lock("bucket:{$connection->id}:{$name}", 120);
        abort_unless($lock->get(), 409, 'Cette création est déjà en cours.');
        try {
            return $this->create($connection, $name);
        } finally {
            $lock->release();
        }
    }

    private function create(Connection $connection, string $name): RedirectResponse
    {
        $api = Connectors::s3($connection);
        $lost = null;
        try {
            // Relu avant d'écrire : AWS us-east-1 accepte de recréer un bucket déjà à toi, en réinitialisant ses droits.
            if (in_array($name, array_column($api->buckets(), 'name'), true)) {
                throw ValidationException::withMessages(['name' => 'Ce bucket existe déjà dans cette connexion.']);
            }
        } catch (ApiException $e) {
            throw ValidationException::withMessages(['name' => $e->getMessage().' Rien n’a été créé.']);
        }
        try {
            $api->createBucket($name);
        } catch (ApiException $e) {
            if (! in_array($e->kind, ['timeout', 'server'], true)) {
                throw ValidationException::withMessages(['name' => $e->getMessage()]);
            }
            $lost = $e;
        }
        SyncConnection::dispatchSync($connection->id);
        $connection->refresh();
        $after = ['bucket' => $name, 'region' => data_get($connection->meta, 'region')];
        // Réponse perdue : seule la liste relue fait foi. La demande n'est jamais renvoyée.
        if ($lost && ! $this->has($connection, $name)) {
            Audit::log($this->workspace(), 'bucket.uncertain', "Création du bucket « {$name} » sur « {$connection->name} » : résultat incertain", null, $after, 'warning');
            $this->toast("Résultat incertain : « {$name} » n’apparaît pas dans la liste. La demande n’est pas renvoyée. Attends une minute, puis synchronise avant de recommencer.", 'error');

            return back();
        }
        Audit::log($this->workspace(), 'bucket.created', "Bucket privé « {$name} » créé sur « {$connection->name} »", null, $after);
        $this->toast("Bucket « {$name} » créé.");

        return back();
    }

    /** Seul un bucket relevé à la dernière lecture est accessible. */
    private function known(Connection $connection, string $bucket): void
    {
        abort_unless($connection->provider === 's3' && $this->has($connection, $bucket), 404);
    }

    private function has(Connection $connection, string $bucket): bool
    {
        return in_array($bucket, array_column(data_get($connection->inventory, 'buckets', []), 'name'), true);
    }

    /** @return array<string, ?string> */
    private function location(Request $request): array
    {
        return $request->validate(['prefixe' => ['nullable', 'string', 'max:1024'], 'suite' => ['nullable', 'string', 'max:4096']]);
    }
}
