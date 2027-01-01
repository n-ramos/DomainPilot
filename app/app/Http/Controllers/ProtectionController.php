<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Cloudflare\Cloudflare;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Net\SafeHttp;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\ServiceState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Cloudflare et Turnstile. L'activation passe par l'assistant ; ici, l'exploitation courante. */
class ProtectionController extends Controller
{
    public function index(): Response
    {
        $rows = Domain::query()->visibleTo($this->user())->whereNull('archived_at')->with(['serviceStates', 'hosts', 'zone.connection', 'zone.records'])->orderBy('fqdn')->get();

        return Inertia::render('security/Index', ['domains' => $rows->map(fn (Domain $d) => [
            'id' => $d->id, 'unicode' => $d->unicode, 'protection' => $d->protection(),
            'services' => collect(['https_strict', 'waf', 'dnssec', 'turnstile'])->mapWithKeys(fn ($s) => [$s => ['wanted' => $d->wants($s), 'state' => $d->service($s)?->state, 'message' => $d->service($s)?->message]]),
        ])]);
    }

    /** Lecture en direct, à la demande. */
    public function live(Domain $domain): JsonResponse
    {
        [$cf, $zone] = $this->zone($domain);
        $read = function (callable $f): mixed {
            try {
                return ['value' => $f()];
            } catch (ApiException $e) {
                return ['error' => $e->getMessage()];
            }
        };

        return response()->json([
            'ssl' => $read(fn () => $cf->setting($zone, 'ssl')), 'https' => $read(fn () => $cf->setting($zone, 'always_use_https')), 'dnssec' => $read(fn () => $cf->dnssec($zone)['status'] ?? 'disabled'),
            'rules' => $read(fn () => array_map(fn ($r) => ['description' => $r['description'] ?? 'Sans nom', 'action' => $r['action'] ?? '', 'enabled' => $r['enabled'] ?? true], $cf->firewallRules($zone))),
            'managed' => $read(fn () => $cf->managedRulesets($zone)), 'traffic' => $read(fn () => $cf->traffic($zone)),
            'cache_level' => $read(fn () => $cf->setting($zone, 'cache_level')), 'browser_cache_ttl' => $read(fn () => $cf->setting($zone, 'browser_cache_ttl')),
        ]);
    }

    public function purge(Domain $domain): RedirectResponse
    {
        [$cf, $zone] = $this->zone($domain);
        $cf->purgeCache($zone);
        Audit::log($domain, 'cloudflare.purge', 'Cache Cloudflare vidé');
        $this->toast('Cache vidé.');

        return back();
    }

    public function setting(Request $request, Domain $domain): RedirectResponse
    {
        $allowed = ['ssl' => ['full', 'strict'], 'always_use_https' => ['on', 'off'], 'cache_level' => ['aggressive', 'basic', 'simplified'], 'browser_cache_ttl' => [0, 1800, 7200, 14400, 86400]];
        $data = $request->validate(['key' => ['required', Rule::in(array_keys($allowed))]]);
        $value = $request->validate(['value' => ['required', Rule::in($allowed[$data['key']])]])['value'];
        [$cf, $zone] = $this->zone($domain);
        $value = $data['key'] === 'browser_cache_ttl' ? (int) $value : $value;
        $before = $cf->setting($zone, $data['key']);
        $cf->setSetting($zone, $data['key'], $value);
        Audit::log($domain, 'cloudflare.setting', "Réglage Cloudflare {$data['key']} modifié", ['value' => $before], ['value' => $value]);
        if (in_array($data['key'], ['ssl', 'always_use_https'], true) && $domain->service('https_strict')) {
            $ok = $cf->setting($zone, 'ssl') === 'strict' && $cf->setting($zone, 'always_use_https') === 'on';
            $domain->setService('https_strict', $ok ? 'active' : 'disabled', $ok ? null : 'Désactivé manuellement.');
        }
        $this->toast('Réglage appliqué chez Cloudflare.');

        return back();
    }

    /** @return array{0: Cloudflare, 1: string} */
    private function zone(Domain $domain): array
    {
        $zone = $domain->zone;
        abort_unless($zone?->connection?->provider === 'cloudflare' && $zone->remote_id, 422, 'Ce domaine n’utilise pas Cloudflare.');

        return [Connectors::cloudflare($zone->connection), $zone->remote_id];
    }

    // --- Turnstile ------------------------------------------------------------

    public function revealSecret(Domain $domain): JsonResponse
    {
        $state = $this->widget($domain);
        Audit::log($domain, 'turnstile.revealed', 'Secret Turnstile affiché', level: 'warning');

        return response()->json(['secret' => $state->secret])->header('Cache-Control', 'no-store');
    }

    public function rotateSecret(Domain $domain): RedirectResponse
    {
        $state = $this->widget($domain);
        $secret = $this->turnstile($domain, $state)->rotateWidgetSecret((string) data_get($state->data, 'sitekey'));
        $domain->setService('turnstile', 'action_required', 'Secret renouvelé : mets à jour l’application sous deux heures.', [], $secret);
        Audit::log($domain, 'turnstile.rotated', 'Secret Turnstile renouvelé');
        $this->toast('Nouveau secret créé. L’ancien reste valide deux heures.');

        return back();
    }

    /** Vérifie que la page publique charge bien le widget : c'est une présence, pas une preuve de validation serveur. */
    public function verifyWidget(Request $request, Domain $domain, SafeHttp $http): RedirectResponse
    {
        $state = $this->widget($domain);
        $path = $request->validate(['path' => ['required', 'string', 'max:200', 'regex:#^/[A-Za-z0-9/_.~-]*$#']])['path'];
        try {
            $html = $http->get('https://'.$domain->fqdn.$path)['response']->body();
        } catch (\RuntimeException $e) {
            $this->toast('Page illisible : '.$e->getMessage(), 'error');

            return back();
        }
        $found = str_contains($html, (string) data_get($state->data, 'sitekey'));
        $domain->setService('turnstile', $found ? 'active' : 'action_required', $found ? 'Clé publique trouvée sur '.$path.'. La validation côté serveur reste à tester avec un envoi réel.' : 'Clé publique absente de '.$path.'. Si le formulaire est rendu en JavaScript, contrôle-le dans le navigateur.', ['page' => $path]);
        $this->toast($found ? 'Widget trouvé sur la page.' : 'Widget introuvable dans le HTML de cette page.', $found ? 'success' : 'warning');

        return back();
    }

    public function deleteWidget(Request $request, Domain $domain): RedirectResponse
    {
        $request->validate(['confirm' => ['required', Rule::in([$domain->fqdn, $domain->unicode])]], ['confirm.*' => 'Saisis le nom exact du domaine.']);
        $state = $this->widget($domain);
        $this->turnstile($domain, $state)->deleteWidget((string) data_get($state->data, 'sitekey'));
        $state->delete();
        $domain->update(['services' => ['turnstile' => false] + ($domain->services ?? [])]);
        Audit::log($domain, 'turnstile.deleted', 'Widget Turnstile supprimé', ['sitekey' => data_get($state->data, 'sitekey')], level: 'warning');
        $this->toast('Widget supprimé chez Cloudflare. Retire-le aussi de l’application.');

        return back();
    }

    private function widget(Domain $domain): ServiceState
    {
        $state = $domain->service('turnstile');
        abort_unless($state && data_get($state->data, 'sitekey'), 404);

        return $state;
    }

    private function turnstile(Domain $domain, ServiceState $state): Cloudflare
    {
        return Connectors::cloudflare(Connection::where('workspace_id', $domain->workspace_id)->findOrFail(data_get($state->data, 'connection_id')));
    }
}
