<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Application\Discovery;
use App\Application\EnvFile;
use App\Application\Operations\Operations;
use App\Application\Operations\Steps\DetachHost;
use App\Application\Planning\Plan;
use App\Application\Previews\PreviewService;
use App\Infrastructure\Connectors\Connectors;
use App\Jobs\CapturePreview;
use App\Jobs\CheckHost;
use App\Models\Domain;
use App\Models\Host;
use App\Models\Incident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HostController extends Controller
{
    public function update(Request $request, Domain $domain, Host $host): RedirectResponse
    {
        $path = ['string', 'max:200', 'regex:#^/[A-Za-z0-9/_.~?=&%-]*$#'];
        $data = $request->validate([
            'monitor_enabled' => ['sometimes', 'boolean'], 'monitor_interval' => ['sometimes', 'integer', Rule::in([1, 5, 10, 15, 30, 60])], 'health_path' => ['sometimes', 'nullable', ...$path],
            'preview_enabled' => ['sometimes', 'boolean'], 'preview_interval' => ['sometimes', 'integer', Rule::in([6, 12, 24, 72, 168])],
            'preview_masks' => ['sometimes', 'nullable', 'array', 'max:10'], 'preview_masks.*' => ['string', 'max:120', 'regex:/^[#.\[\]\w="\' >:()-]+$/'],
        ]);
        if (($data['preview_enabled'] ?? false) && (! $host->hasSite() || $host->redirect_to)) {
            throw ValidationException::withMessages(['preview_enabled' => 'Cet hôte ne sert pas de page à capturer.']);
        }
        $before = $host->only(array_keys($data));
        $host->fill($data);
        if ($host->isDirty('monitor_enabled') && $host->monitor_enabled) {
            $host->next_check_at = now();
        }
        if ($host->isDirty('preview_enabled') && $host->preview_enabled) {
            $host->next_preview_at = now();
        }
        $host->save();
        if ($host->wasChanged('monitor_enabled') && ! $host->monitor_enabled) {
            Incident::close([$host->id]);
        }
        $services = $domain->services ?? [];
        // Seul le réglage changé compte : couper une capture ne vaut pas refus de la surveillance.
        foreach (['monitoring' => 'monitor_enabled', 'preview' => 'preview_enabled'] as $service => $column) {
            if (array_key_exists($column, $data)) {
                $services[$service] = $domain->hosts()->where($column, true)->exists();
            }
        }
        $domain->update(['services' => $services]);
        Audit::log($domain, 'host.updated', "Réglages de {$host->fqdn()} modifiés", $before, $data);
        $this->toast('Réglages enregistrés.');

        return back();
    }

    public function detach(Request $request, Domain $domain, Host $host, Operations $operations): RedirectResponse
    {
        $remote = $request->boolean('remote') && $host->hosted() && $host->remote_id;
        $label = Connectors::label($host->target);
        $name = $host->fqdn();
        $input = ['connection_id' => $host->connection_id, 'remote_id' => $host->remote_id, 'service_type' => $host->service_type, 'service_id' => $host->service_id];
        if ($remote) {
            $plan = (new Plan)->step('detach', 'host_detach', "Retirer {$name} de {$label}", "Seule cette route est supprimée. L’application {$host->service_label} reste en place.", $input);
            $operation = $operations->start($domain, 'detach', "Détacher {$name}", $plan, $this->user()->id, sync: true);
            if ($operation->status !== 'succeeded') {
                return to_route('operations.show', $operation);
            }
        }
        if (! $remote) {
            // La route existe encore sur la plateforme : la synchronisation automatique ne doit pas la remettre.
            Discovery::ignore($domain->workspace, [$name]);
            DetachHost::forget($host, $this->user()->id);
        }
        $this->toast($remote ? $operation->steps()->value('message').' L’entrée DNS est conservée : supprime-la dans la zone si elle ne sert plus.' : 'Route retirée de DomainPilot.'.($host->hosted() ? " Rien n’a changé chez {$label}." : ''));

        return back();
    }

    public function check(Domain $domain, Host $host): RedirectResponse
    {
        abort_unless($host->hasSite(), 422, 'Aucun site à contrôler.');
        CheckHost::dispatch($host->id);
        $this->toast('Contrôle demandé.', 'info');

        return back();
    }

    public function capture(Domain $domain, Host $host): RedirectResponse
    {
        abort_unless(PreviewService::eligible($host), 422, 'Aperçu désactivé pour cet hôte.');
        CapturePreview::dispatch($host->id, 'desktop');
        CapturePreview::dispatch($host->id, 'mobile');
        $this->toast('Capture demandée. L’image actuelle reste affichée en attendant.', 'info');

        return back();
    }

    /** Diff des variables visées. Les secrets ne quittent pas le serveur. */
    public function environment(Request $request, Domain $domain, Host $host): JsonResponse
    {
        abort_unless($host->hosted() && $host->connection, 422, 'Cet hôte n’est pas relié à une application.');
        $data = $request->validate(['keys' => ['required', 'array', 'min:1'], 'keys.*' => ['string', Rule::in(array_keys(EnvFile::proposals($domain)))]]);
        $api = Connectors::platform($host->connection);
        $env = (string) ($api->service((string) $host->service_type, (string) $host->service_id)['env'] ?? '');
        $rows = [];
        foreach (EnvFile::resolve($domain, $data['keys'], $api::RAW_ENV) as $key => $value) {
            $current = EnvFile::get($env, $key);
            $hide = fn (?string $v) => $v === null ? null : (EnvFile::isSecret($key) ? '••••••' : $v);
            $rows[] = ['key' => $key, 'before' => $hide($current), 'after' => $hide($value), 'changed' => $current !== $value];
        }

        return response()->json(['rows' => $rows, 'fingerprint' => EnvFile::fingerprint($env, $data['keys'])]);
    }

    public function applyEnvironment(Request $request, Domain $domain, Host $host, Operations $operations): RedirectResponse
    {
        abort_unless($host->hosted(), 422);
        $data = $request->validate(['keys' => ['required', 'array', 'min:1'], 'keys.*' => ['string'], 'fingerprint' => ['required', 'string', 'size:64'], 'redeploy' => ['boolean']]);
        $plan = (new Plan)->step('env', 'dokploy_env', 'Variables de '.$host->service_label, implode(', ', $data['keys']).'. Les autres variables ne changent pas.', ['host_id' => $host->id, 'keys' => $data['keys'], 'fingerprint' => $data['fingerprint']]);
        if ($data['redeploy'] ?? false) {
            $plan->step('redeploy', 'dokploy_redeploy', 'Redéployer '.$host->service_label, 'Uniquement cette application.', ['host_id' => $host->id], ['env']);
        }

        return to_route('operations.show', $operations->start($domain, 'environment', 'Variables de '.$host->service_label, $plan, $this->user()->id));
    }

    public function redeploy(Domain $domain, Host $host, Operations $operations): RedirectResponse
    {
        abort_unless($host->hosted(), 422);
        $plan = (new Plan)->step('redeploy', 'dokploy_redeploy', 'Redéployer '.$host->service_label, 'Uniquement cette application.', ['host_id' => $host->id]);

        return to_route('operations.show', $operations->start($domain, 'redeploy', 'Redéploiement de '.$host->service_label, $plan, $this->user()->id));
    }
}
