<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Infrastructure\Connectors\Connector;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Platform;
use App\Infrastructure\Net\BlockedDestination;
use App\Infrastructure\Net\SafeHttp;
use App\Infrastructure\Net\UnresolvedHost;
use App\Jobs\SyncConnection;
use App\Models\Connection;
use App\Models\Domain;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ConnectionController extends Controller
{
    private const OWNER = ['type', 'given', 'family', 'orgname', 'email', 'phone', 'streetaddr', 'zip', 'city', 'country'];

    public function index(): Response
    {
        $list = $this->workspace()->connections()->where('status', '!=', 'disconnected')->orderBy('provider')->orderBy('name')->get();

        return Inertia::render('connections/Index', [
            'connections' => $list->map(fn (Connection $c) => [
                'id' => $c->id, 'provider' => $c->provider, 'label' => Connectors::label($c->provider), 'name' => $c->name, 'base_url' => $c->base_url, 'fields' => (object) array_intersect_key($c->meta ?? [], self::plain($c->provider)), 'status' => $c->status, 'error' => $c->last_error, 'synced_at' => $c->last_synced_at,
                'capabilities' => $c->capabilities ?? (object) [], 'used_by' => Domain::where('registrar_id', $c->id)->orWhere('dns_id', $c->id)->orWhereHas('hosts', fn ($h) => $h->where('connection_id', $c->id))->count(),
                'has_owner' => data_get($c->credentials, 'owner') !== null,
                'deploy_hook' => in_array($c->provider, Connectors::with(Platform::class), true) && data_get($c->credentials, 'hook') ? route('webhooks.deployed', ['platform' => $c->provider, 'connection' => $c->id, 'token' => data_get($c->credentials, 'hook')]) : null,
            ]),
            'providers' => array_map(fn (string $class) => $class::describe(), Connectors::MAP),
            'capabilities' => Connector::CAPABILITIES,
            'auto_sync' => (bool) $this->workspace()->setting('auto_sync'),
            'environment' => ['resend' => (bool) config('domainpilot.resend.admin_key'), 'google' => (bool) config('domainpilot.google.client_id'), 'google_redirect' => route('google.callback'), 'purchases' => (bool) config('domainpilot.purchases_enabled')],
        ]);
    }

    public function store(Request $request, SafeHttp $http): RedirectResponse
    {
        $data = $this->validated($request, $http, null);
        $data['credentials'] += in_array($data['provider'], Connectors::with(Platform::class), true) ? ['hook' => Str::random(40)] : [];
        $c = $this->workspace()->connections()->updateOrCreate(['provider' => $data['provider'], 'name' => $data['name']], $data + ['status' => 'unknown', 'last_error' => null]);

        return $this->tested($c, 'ajoutée');
    }

    public function update(Request $request, Connection $connection, SafeHttp $http): RedirectResponse
    {
        $data = $this->validated($request, $http, $connection);
        // Un champ de jeton laissé vide conserve le secret actuel.
        $data['credentials'] = array_merge($connection->credentials ?? [], $data['credentials']);
        $connection->update($data);

        return $this->tested($connection, 'modifiée');
    }

    private function tested(Connection $c, string $verb): RedirectResponse
    {
        Audit::log($this->workspace(), 'connection.saved', Connectors::label($c->provider)." « {$c->name} » {$verb}");
        SyncConnection::dispatchSync($c->id);
        $c->refresh();
        $c->status === 'connected' ? $this->toast('Connexion vérifiée.') : $this->toast('Enregistrée, mais le test a échoué. '.$c->last_error, 'error');

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, SafeHttp $http, ?Connection $current): array
    {
        $provider = $current->provider ?? $request->string('provider')->toString();
        $class = Connectors::MAP[$provider] ?? null;
        $fields = $class ? $class::FIELDS : [];
        // Le secret enregistré ne part jamais vers une autre adresse : il faut le saisir de nouveau.
        $moved = $current && isset($fields['base_url']) && self::address($request->input('base_url')) !== $current->base_url;
        $owner = $class && $class::OWNER && $request->filled('owner.email');
        $data = $request->validate([
            // Google se connecte par OAuth, jamais par ce formulaire.
            'provider' => [$current ? 'exclude' : 'required', Rule::in(array_diff(array_keys(Connectors::MAP), ['google']))],
            'name' => ['required', 'string', 'max:60', Rule::unique('connections')->where('workspace_id', $this->workspace()->id)->where('provider', $provider)->whereNot('status', 'disconnected')->ignore($current)],
            ...($class ? $class::rules($current && ! $moved) : []),
            'owner' => [$owner ? 'array' : 'exclude'], 'owner.type' => ['nullable', 'in:individual,company'], 'owner.given' => ['required_with:owner.email', 'string', 'max:80'], 'owner.family' => ['required_with:owner.email', 'string', 'max:80'], 'owner.orgname' => ['nullable', 'required_if:owner.type,company', 'string', 'max:120'], 'owner.email' => ['nullable', 'email'], 'owner.phone' => ['required_with:owner.email', 'regex:/^\+\d{1,3}\.\d{4,14}$/'], 'owner.streetaddr' => ['required_with:owner.email', 'string', 'max:200'], 'owner.zip' => ['required_with:owner.email', 'string', 'max:20'], 'owner.city' => ['required_with:owner.email', 'string', 'max:80'], 'owner.country' => ['required_with:owner.email', 'string', 'size:2', 'uppercase'],
        ], ['base_url.url' => 'Indique une adresse HTTPS complète.', ...($moved ? array_fill_keys(array_map(fn ($k) => $k.'.required', array_keys($fields)), 'L’adresse change : saisis de nouveau ce champ.') : []), 'owner.phone.regex' => 'Format attendu : +33.612345678.'], array_diff_key(array_map(fn (array $f) => lcfirst($f['label']), $fields), (array) __('validation.attributes')));
        if (isset($data['base_url'])) {
            try {
                $http->inspect($data['base_url']);
            } catch (BlockedDestination|UnresolvedHost $e) {
                throw ValidationException::withMessages(['base_url' => $e->getMessage()]);
            }
            $data['base_url'] = self::address($data['base_url']);
        }
        $credentials = array_filter(array_intersect_key($data, array_filter($fields, fn (array $f) => $f['secret'] ?? false)) + ['owner' => $owner ? ['type' => $request->input('owner.type', 'individual')] + array_filter(array_intersect_key($data['owner'], array_flip(self::OWNER))) : null]);
        // Un champ facultatif vidé efface l'ancienne valeur ; un champ absent n'y touche pas.
        $meta = array_filter(array_merge($current->meta ?? [], array_intersect_key($data, self::plain($provider))), fn ($v) => $v !== null);

        return array_intersect_key($data, array_flip(['provider', 'name', 'base_url'])) + ['credentials' => $credentials, 'meta' => $meta];
    }

    /** Champs du formulaire rangés en clair dans meta. @return array<string, array<string, mixed>> */
    private static function plain(string $provider): array
    {
        $class = Connectors::MAP[$provider] ?? null;

        return $class ? array_filter(array_diff_key($class::FIELDS, ['base_url' => 1]), fn (array $f) => ! ($f['secret'] ?? false)) : [];
    }

    private static function address(mixed $url): string
    {
        return is_string($url) ? rtrim((string) preg_replace('#/api(/v1)?/?$#', '', $url), '/') : '';
    }

    /** Rapprochement automatique des domaines. Lecture seule chez les fournisseurs. */
    public function auto(Request $request): RedirectResponse
    {
        $on = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $ws = $this->workspace();
        $ws->update(['settings' => ['auto_sync' => $on] + ($ws->settings ?? [])]);
        Audit::log($ws, 'settings.auto_sync', $on ? 'Synchronisation automatique activée' : 'Synchronisation automatique arrêtée');
        if ($on) {
            $ws->connections()->where('status', '!=', 'disconnected')->pluck('id')->each(fn ($id) => SyncConnection::dispatch($id));
        }
        $this->toast($on ? 'Synchronisation lancée. Tes domaines arrivent dans quelques minutes.' : 'Synchronisation automatique arrêtée. Les fiches existantes restent.');

        return back();
    }

    public function sync(Connection $connection): RedirectResponse
    {
        SyncConnection::dispatchSync($connection->id);
        $connection->refresh();
        $connection->status === 'connected' ? $this->toast('Synchronisation terminée.') : $this->toast((string) $connection->last_error, 'error');

        return back();
    }

    /** Efface le secret et garde l'historique. Aucune ressource distante n'est supprimée. */
    public function destroy(Connection $connection): RedirectResponse
    {
        $connection->update(['status' => 'disconnected', 'credentials' => null, 'capabilities' => null, 'inventory' => null, 'last_error' => null, 'name' => mb_substr($connection->name, 0, 200).' · '.now()->format('d/m/Y H:i:s')]);
        Audit::log($this->workspace(), 'connection.removed', Connectors::label($connection->provider)." « {$connection->name} » déconnectée", level: 'warning');
        $this->toast('Connexion retirée. Pense à révoquer la clé chez le fournisseur.');

        return back();
    }
}
