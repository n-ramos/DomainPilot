<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Application\Discovery;
use App\Application\Dns\ZoneService;
use App\Application\EnvFile;
use App\Application\Monitoring\Uptime;
use App\Application\Previews\PreviewService;
use App\Domain\Dns\ZoneValidator;
use App\Domain\Fr;
use App\Http\Support\DomainPresenter;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Platform;
use App\Infrastructure\Connectors\Registrar;
use App\Jobs\CheckDomain;
use App\Models\Check;
use App\Models\Domain;
use App\Models\Host;
use App\Models\Incident;
use App\Models\Operation;
use App\Models\Preview;
use App\Models\Project;
use App\Models\SearchStat;
use App\Models\ServiceState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class DomainController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $this->user();
        $page = DomainPresenter::query($user, $request)->paginate(24)->withQueryString();
        $ws = $this->workspace();
        // Un membre ne voit que les connexions utilisées par ses propres domaines.
        $mine = Domain::query()->visibleTo($user)->select('id');

        return Inertia::render('domains/Index', [
            'domains' => ['data' => DomainPresenter::cards($page->items()), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()],
            'filters' => $request->only('q', 'statut', 'projet', 'registrar', 'serveur', 'mail', 'service'),
            'options' => [
                'projects' => ($user->isOwner() ? $ws->projects() : $user->projects())->orderBy('name')->get(['projects.id', 'name', 'client']),
                'registrars' => $ws->connections()->whereIn('provider', Connectors::with(Registrar::class))->unless($user->isOwner(), fn ($q) => $q->whereIn('id', Domain::query()->whereIn('id', $mine)->select('registrar_id')))->get(['id', 'name']),
                'servers' => $ws->connections()->whereIn('provider', Connectors::with(Platform::class))->unless($user->isOwner(), fn ($q) => $q->whereIn('id', Host::query()->whereIn('domain_id', $mine)->select('connection_id')))->get(['id', 'name']),
            ],
            'importable' => Inertia::optional(fn () => $user->isOwner() ? app(Discovery::class)->candidates($ws) : []),
            'auto_sync' => (bool) $ws->setting('auto_sync'),
        ]);
    }

    /** Import : lecture seule chez les fournisseurs, création de fiches locales. */
    public function import(Request $request, Discovery $discovery): RedirectResponse
    {
        $data = $request->validate(['domains' => ['required', 'array', 'min:1', 'max:200'], 'domains.*' => ['string', 'max:253'], 'auto' => ['sometimes', 'boolean'], 'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')->where('workspace_id', $this->workspace()->id)]]);
        $ws = $this->workspace();
        $count = $discovery->import($ws, $data['domains'], $data['project_id'] ?? null);
        if (isset($data['auto'])) {
            $ws->refresh()->update(['settings' => ['auto_sync' => (bool) $data['auto']] + ($ws->settings ?? [])]);
            if ($data['auto']) {
                // Ce qui n'a pas été coché est un refus, pas un oubli à rattraper dans l'heure.
                Discovery::ignore($ws, array_column($discovery->candidates($ws), 'fqdn'));
            }
        }
        $this->toast($count === 0 ? 'Aucun nouveau domaine à importer.' : Fr::count($count, 'domaine', 'importé').'. Zones et échéances se lisent en arrière-plan.', $count === 0 ? 'warning' : 'success');

        return to_route('domains.index');
    }

    public function show(Request $request, Domain $domain, ZoneService $zones): Response
    {
        $domain->load(['project', 'registrar', 'dns', 'hosts.connection', 'serviceStates', 'mailDomains', 'zone.connection']);
        $tab = in_array($t = $request->string('onglet', 'resume')->toString(), ['resume', 'routes', 'messagerie', 'protection', 'seo', 'monitoring', 'zone', 'apercu'], true) ? $t : 'resume';
        $sites = $domain->hosts->filter(fn (Host $h) => $h->hasSite());
        $ids = $sites->pluck('id')->values()->all();

        return Inertia::render('domains/Show', [
            'tab' => $tab,
            'can' => ['edit' => $request->user()->can('update', $domain), 'own' => $this->user()->isOwner()],
            'card' => fn () => DomainPresenter::cards([$domain->load(['incidents' => fn ($i) => $i->whereNull('resolved_at')])])[0],
            'domain' => fn () => [
                ...$domain->only('id', 'fqdn', 'unicode', 'state', 'environment', 'profile', 'client', 'tags', 'notes', 'project_id', 'registrar_id', 'registrar_label', 'privacy', 'auto_renew', 'expires_at', 'purchase_price', 'renewal_price', 'currency', 'nameservers', 'services', 'archived_at', 'created_at'),
                'dns_provider' => $domain->zone?->connection->name ?? 'DNS externe', 'zone_status' => $domain->zone?->status, 'zone_synced_at' => $domain->zone?->synced_at,
                'expected_nameservers' => data_get($domain->service('cloudflare')?->data, 'nameservers', []),
            ],
            'states' => fn () => $domain->serviceStates->mapWithKeys(fn (ServiceState $s) => [$s->service => ['state' => $s->state, 'message' => $s->message, 'checked_at' => $s->checked_at, 'data' => $s->data, 'has_secret' => $s->secret !== null]]),
            'hosts' => fn () => $domain->hosts->map(fn (Host $h) => $h->only('id', 'name', 'environment', 'target', 'connection_id', 'service_type', 'service_id', 'service_label', 'compose_service', 'port', 'path', 'certificate', 'address', 'redirect_to', 'remote_id', 'preview_enabled', 'monitor_enabled', 'monitor_interval', 'health_path', 'preview_interval', 'preview_masks') + ['fqdn' => $h->setRelation('domain', $domain)->fqdn(), 'server' => $h->connection?->name, 'proxied' => $domain->proxied($h)]),
            'operations' => fn () => $domain->operations()->latest()->limit(8)->get(['id', 'title', 'status', 'created_at', 'finished_at']),
            'projects' => fn () => $this->user()->isOwner() ? $this->workspace()->projects()->orderBy('name')->get(['id', 'name']) : [],
            'sites' => $tab === 'resume' ? fn () => $this->sites($domain, $ids) : null,
            'untracked' => $tab === 'resume' && $this->user()->isOwner() && ! $domain->archived_at ? fn () => app(Discovery::class)->untracked($domain) : [],
            'mail' => $tab === 'messagerie' ? fn () => MailController::present($domain) : null,
            'zone' => $tab === 'zone' ? fn () => $this->zone($domain, $zones) : null,
            'monitoring' => $tab === 'monitoring' ? fn () => $this->monitoring($domain, $ids) : null,
            'seo' => $tab === 'seo' ? fn () => $domain->hasMany(SearchStat::class)->get()->mapWithKeys(fn ($s) => [$s->days => ['data' => $s->data, 'fetched_at' => $s->fetched_at]]) : null,
            'previews' => $tab === 'apercu' ? fn () => $this->previews($sites) : null,
            'activity' => $tab === 'resume' ? fn () => $domain->auditLogs()->with('user:id,name')->latest('id')->limit(12)->get()->map(fn ($l) => ['id' => $l->id, 'summary' => $l->summary, 'level' => $l->level, 'at' => $l->created_at, 'user' => $l->user?->name]) : null,
            'env_keys' => $tab === 'routes' && $this->user()->isOwner() ? fn () => array_map(fn ($k) => ['key' => $k, 'secret' => EnvFile::isSecret($k)], array_keys(EnvFile::proposals($domain))) : null,
        ]);
    }

    /** Les captures de tous les sites se lisent en une requête. @param Collection<int, Host> $sites @return Collection<int, array<string, mixed>> */
    private function previews(Collection $sites): Collection
    {
        $previews = Preview::query()->whereIn('host_id', $sites->pluck('id'))->whereIn('status', ['success', 'failed'])->latest('id')->get()->groupBy('host_id');

        return $sites->filter(fn (Host $h) => ! $h->redirect_to)->values()->map(fn (Host $h) => [
            'host_id' => $h->id, 'fqdn' => $h->label(), 'enabled' => $h->preview_enabled, 'eligible' => PreviewService::eligible($h),
            'versions' => ($previews[$h->id] ?? collect())->where('status', 'success')->values()->map(fn (Preview $p) => DomainPresenter::preview($p)),
            'failure' => ($previews[$h->id] ?? collect())->firstWhere('status', 'failed')?->only(['reason', 'format', 'captured_at']),
        ]);
    }

    /** @return array<string, mixed> */
    private function zone(Domain $domain, ZoneService $zones): array
    {
        $zone = $zones->for($domain);
        $records = $zones->local($zone);

        return [
            'status' => $zone->status, 'complete' => $zone->complete, 'synced_at' => $zone->synced_at, 'remote' => $zones->isRemote($zone), 'provider' => $zone->connection?->name,
            'proxy' => $zone->connection?->provider === 'cloudflare', 'hash' => $zone->hash,
            'records' => $zone->records()->orderBy('type')->orderBy('name')->get(['id', 'type', 'name', 'content', 'ttl', 'priority', 'proxied', 'comment', 'origin', 'remote_id']),
            'issues' => [...ZoneValidator::check($records), ...$zones->routeIssues($domain, $records)],
            'versions' => $zone->versions()->with('user:id,name')->latest('id')->limit(20)->get()->map(fn ($v) => ['id' => $v->id, 'reason' => $v->reason, 'at' => $v->created_at, 'user' => $v->user?->name, 'count' => count($v->records)]),
        ];
    }

    /** État de chaque site, en une requête pour tous. @param list<int> $ids @return array<int, array<string, mixed>> */
    private function sites(Domain $domain, array $ids): array
    {
        $uptime = Uptime::percent($ids);
        $last = Check::query()->whereIn('host_id', $ids)->where('checked_at', '>', now()->subDays(7))->selectRaw('distinct on (host_id) host_id, status, error, checked_at')->orderBy('host_id')->orderByDesc('checked_at')->get()->keyBy('host_id');

        return collect($ids)->map(fn (int $id) => ['id' => $id, 'uptime' => $uptime[$id] ?? null, 'status' => $last[$id]->status ?? null, 'error' => $last[$id]->error ?? null, 'checked_at' => $last[$id]->checked_at ?? null])->all();
    }

    /** Suit et surveille des sites déjà en ligne. Fiches locales seulement. */
    public function track(Request $request, Domain $domain, Discovery $discovery): RedirectResponse
    {
        $data = $request->validate(['sites' => ['required', 'array', 'min:1', 'max:200'], 'sites.*' => ['string', 'max:253']]);
        abort_if($domain->archived_at !== null, 409, 'Réactive ce domaine avant de suivre ses sites.');
        abort_if($domain->operations()->whereIn('status', ['running', 'queued', 'waiting'])->exists(), 409, 'Une opération est en cours sur ce domaine. Réessaie une fois terminée.');
        $count = $discovery->track($domain, $data['sites']);
        $this->toast($count === 0 ? 'Aucun site à ajouter : la liste a changé.' : Fr::count($count, 'site', 'surveillé').'. Les premiers contrôles arrivent d’ici quelques minutes.', $count === 0 ? 'warning' : 'success');

        return back();
    }

    /** @param list<int> $ids @return array<string, mixed> */
    private function monitoring(Domain $domain, array $ids): array
    {
        $uptime = Uptime::percent($ids);
        $bars = Uptime::bars($ids, 48, 30);
        $certs = DomainPresenter::certificates($ids);
        $latency = Uptime::latency($ids);
        $last = Check::query()->whereIn('host_id', $ids)->selectRaw('distinct on (host_id) host_id, status, http_status, latency_ms, error, checked_at, source')->orderBy('host_id')->orderByDesc('id')->get()->keyBy('host_id');

        return [
            'hosts' => $domain->hosts->whereIn('id', $ids)->values()->map(fn (Host $h) => ['id' => $h->id, 'uptime' => $uptime[$h->id] ?? null, 'bars' => $bars[$h->id], 'latency' => $latency[$h->id] ?? [], 'certificate' => $certs[$h->id] ?? null, 'last' => $last[$h->id] ?? null]),
            'incidents' => $domain->incidents()->latest('started_at')->limit(20)->get(['id', 'kind', 'message', 'started_at', 'resolved_at']),
            'windows' => $domain->maintenanceWindows()->where('ends_at', '>', now())->orderBy('starts_at')->get(['id', 'reason', 'starts_at', 'ends_at']),
        ];
    }

    public function update(Request $request, Domain $domain): RedirectResponse
    {
        $data = $request->validate([
            'client' => ['nullable', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:5000'], 'tags' => ['array', 'max:20'], 'tags.*' => ['string', 'max:40'],
            'environment' => ['required', Rule::in(['production', 'staging', 'development'])], 'registrar_label' => ['nullable', 'string', 'max:80'],
            'expires_at' => ['nullable', 'date'], 'auto_renew' => ['nullable', 'boolean'], 'purchase_price' => ['nullable', 'numeric', 'min:0', 'max:99999'], 'renewal_price' => ['nullable', 'numeric', 'min:0', 'max:99999'], 'currency' => ['nullable', 'string', 'size:3', 'uppercase'],
            // Changer de projet change qui a accès : réservé au propriétaire.
            'project_id' => [$this->user()->isOwner() ? 'nullable' : 'exclude', 'integer', Rule::exists('projects', 'id')->where('workspace_id', $domain->workspace_id)],
        ]);
        $before = $domain->only(array_keys($data));
        $domain->update($data);
        Audit::log($domain, 'domain.updated', 'Fiche modifiée', $before, $domain->only(array_keys($domain->getChanges())));
        $this->toast('Fiche enregistrée.');

        return back();
    }

    public function archive(Domain $domain): RedirectResponse
    {
        $archived = $domain->archived_at === null;
        $domain->update(['archived_at' => $archived ? now() : null]);
        if ($archived) {
            Incident::where('domain_id', $domain->id)->whereNull('resolved_at')->update(['resolved_at' => now()]);
        }
        Audit::log($domain, 'domain.archived', $archived ? 'Domaine archivé, surveillance arrêtée' : 'Domaine réactivé');
        $this->toast($archived ? 'Domaine archivé. Rien n’a changé chez tes fournisseurs.' : 'Domaine réactivé.');

        return back();
    }

    /** Retire la fiche locale. Aucune ressource distante n'est touchée. */
    public function destroy(Request $request, Domain $domain, PreviewService $previews): RedirectResponse
    {
        $request->validate(['confirm' => ['required', Rule::in([$domain->fqdn, $domain->unicode])]], ['confirm.*' => 'Saisis le nom exact du domaine.']);
        abort_if($domain->operations()->whereIn('status', ['running', 'queued', 'waiting'])->exists(), 409, 'Une opération est en cours.');
        abort_if($domain->operations()->with('steps')->get()->contains(fn (Operation $o) => $o->hasUncertainPurchase()), 409, 'Une commande est en cours de vérification chez le registrar. Archive la fiche si tu veux la masquer : la retirer effacerait la trace de cet achat.');
        Preview::whereIn('host_id', $domain->hosts()->select('id'))->each(fn (Preview $p) => $previews->delete($p));
        Audit::log($domain->workspace, 'domain.removed', "Fiche {$domain->unicode} retirée de DomainPilot", $domain->only('fqdn', 'registrar_id', 'nameservers'), level: 'warning');
        Discovery::ignore($domain->workspace, [$domain->fqdn]);
        $domain->delete();
        $this->toast('Fiche retirée. Le domaine, sa zone et ses applications existent toujours chez tes fournisseurs.');

        return to_route('domains.index');
    }

    public function check(Domain $domain): RedirectResponse
    {
        CheckDomain::dispatch($domain->id);
        $this->toast('Contrôle demandé.', 'info');

        return back();
    }

    public function project(Request $request, ?Project $project = null): RedirectResponse
    {
        $ws = $this->workspace();
        abort_if($project && $project->workspace_id !== $ws->id, 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('projects')->where('workspace_id', $ws->id)->ignore($project)], 'client' => ['nullable', 'string', 'max:120']]);
        $project ? $project->update($data) : $ws->projects()->create($data);
        $this->toast('Projet enregistré.');

        return back();
    }

    public function removeProject(Project $project): RedirectResponse
    {
        abort_if($project->workspace_id !== $this->workspace()->id, 404);
        Audit::log($project->workspace, 'project.removed', "Projet {$project->name} supprimé, domaines conservés");
        $project->delete();
        $this->toast('Projet supprimé. Ses domaines sont conservés, sans projet.');

        return back();
    }
}
