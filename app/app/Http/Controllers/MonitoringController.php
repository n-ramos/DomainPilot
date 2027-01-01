<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Application\Monitoring\Uptime;
use App\Http\Support\DomainPresenter;
use App\Models\Domain;
use App\Models\Host;
use App\Models\Incident;
use App\Models\MaintenanceWindow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MonitoringController extends Controller
{
    public function index(): Response
    {
        $domains = Domain::query()->visibleTo($this->user())->whereNull('archived_at')->orderBy('fqdn')->pluck('unicode', 'id');
        $down = fn ($q) => $q->where('kind', 'down')->whereNull('resolved_at');
        // Les pannes d'abord : elles restent en première page.
        $page = Host::with('domain:id,fqdn,unicode')->whereIn('domain_id', $domains->keys())->where('target', '!=', 'none')->withExists(['incidents as down' => $down])
            ->orderByDesc('down')->orderByDesc('monitor_enabled')->orderBy('domain_id')->orderBy('id')->paginate(50);
        $hosts = $page->getCollection();
        $ids = $hosts->pluck('id')->all();
        $day = Uptime::lastDay($ids);
        $month = Uptime::percent($ids);
        $bars = Uptime::bars($ids);
        $certs = DomainPresenter::certificates($ids);

        return Inertia::render('monitoring/Index', [
            'hosts' => ['data' => $hosts->map(fn (Host $h) => ['id' => $h->id, 'domain_id' => $h->domain_id, 'fqdn' => $h->label(), 'enabled' => $h->monitor_enabled, 'interval' => $h->monitor_interval, 'down' => (bool) $h->getAttribute('down'), 'day' => $day[$h->id]['pct'] ?? null, 'month' => $month[$h->id] ?? null, 'latency' => $day[$h->id]['ms'] ?? null, 'bars' => $bars[$h->id], 'certificate' => $certs[$h->id] ?? null]), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()],
            'domains' => $domains->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values(),
            'incidents' => Incident::with('domain:id,unicode')->whereIn('domain_id', $domains->keys())->latest('started_at')->limit(30)->get()->map(fn (Incident $i) => $i->only('id', 'domain_id', 'kind', 'message', 'started_at', 'resolved_at') + ['domain' => $i->domain->unicode]),
            'windows' => MaintenanceWindow::with('domain:id,unicode')->whereIn('domain_id', $domains->keys())->where('ends_at', '>', now())->orderBy('starts_at')->get()->map(fn ($w) => $w->only('id', 'domain_id', 'reason', 'starts_at', 'ends_at') + ['domain' => $w->domain->unicode]),
        ]);
    }

    public function maintenance(Request $request, Domain $domain): RedirectResponse
    {
        $data = $request->validate(['starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date', 'after:starts_at', 'after:now'], 'reason' => ['nullable', 'string', 'max:200']]);
        $domain->maintenanceWindows()->create($data);
        Audit::log($domain, 'maintenance.created', 'Maintenance planifiée', null, $data);
        $this->toast('Maintenance planifiée. Les alertes seront suspendues pendant ce créneau.');

        return back();
    }

    public function endMaintenance(Domain $domain, MaintenanceWindow $window): RedirectResponse
    {
        $window->starts_at->isFuture() ? $window->delete() : $window->update(['ends_at' => now()]);
        Audit::log($domain, 'maintenance.ended', 'Maintenance terminée ou annulée');
        $this->toast('Maintenance terminée.');

        return back();
    }
}
