<?php

namespace App\Http\Controllers;

use App\Application\Monitoring\Uptime;
use App\Http\Support\DomainPresenter;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\Host;
use App\Models\Incident;
use App\Models\MailMessage;
use App\Models\Operation;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $this->user();
        $visible = fn () => Domain::query()->visibleTo($user)->whereNull('archived_at');
        $ids = $visible()->pluck('id');
        $hostIds = Host::query()->whereIn('domain_id', $ids)->where('monitor_enabled', true)->pluck('id')->all();
        $uptime = Uptime::percent($hostIds);
        $daily = Uptime::daily($hostIds);
        $incidents = Incident::with('domain')->whereIn('domain_id', $ids)->whereNull('resolved_at')->latest('started_at')->get()->sortBy(fn (Incident $i) => $i->kind !== 'down')->values();
        $costs = $visible()->whereNotNull('renewal_price')->selectRaw("coalesce(currency, 'EUR') as cur, sum(renewal_price) as total")->groupBy('cur')->toBase()->pluck('total', 'cur')->map(fn ($v) => (float) $v);
        $expiring = $visible()->whereBetween('expires_at', [now()->subDays(30), now()->addDays(60)])->orderBy('expires_at')->get(['id', 'unicode', 'expires_at', 'auto_renew']);

        $actions = Operation::with(['domain', 'steps'])->whereIn('domain_id', $ids)->whereIn('status', Operation::RESUMABLE)->whereHas('steps', fn ($q) => $q->whereIn('status', Operation::STOPPED))->latest()->limit(5)->get();

        return Inertia::render('Dashboard', [
            'metrics' => [
                'domains' => ['total' => $ids->count(), 'active' => $visible()->where('state', 'active')->count(), 'pending' => $visible()->where('state', 'pending')->count(), 'reserved' => $visible()->where('state', 'reserved')->count(), 'expiring' => $expiring->count()],
                'uptime' => ['value' => $uptime->isEmpty() ? null : round((float) $uptime->avg(), 2), 'hosts' => count($hostIds), 'series' => $daily],
                'mail' => $user->isOwner() ? $this->mail() : null,
                'incidents' => $incidents->count(), 'actions' => $actions->count(),
                'costs' => $costs, 'costs_unknown' => $visible()->whereNull('renewal_price')->count(),
            ],
            'domains' => fn () => DomainPresenter::cards(DomainPresenter::query($user, $request)->limit(24)->get()),
            'filters' => $request->only('q', 'statut'),
            'alerts' => [
                ...$incidents->take(5)->map(fn (Incident $i) => ['tone' => $i->kind === 'down' ? 'error' : 'warning', 'title' => $i->message, 'at' => $i->started_at, 'href' => route('domains.show', [$i->domain_id, 'onglet' => 'monitoring'])]),
                ...$actions->map(fn (Operation $o) => ['tone' => $o->steps->contains('status', 'failed') ? 'error' : 'warning', 'title' => $o->title.' : '.($o->steps->contains('status', 'failed') ? 'étape en échec' : 'action requise'), 'at' => $o->updated_at, 'href' => route('operations.show', $o)]),
                ...$expiring->where('auto_renew', '!==', true)->whereNotIn('id', $incidents->where('kind', 'expiry')->pluck('domain_id'))->take(5)->map(fn (Domain $d) => ['tone' => 'warning', 'title' => $d->unicode.($d->expires_at->isPast() ? ' a expiré' : ' expire le '.$d->expires_at->format('d/m/Y')), 'at' => null, 'href' => route('domains.show', $d)]),
            ],
            'activity' => AuditLog::with('user:id,name')->where('workspace_id', $user->workspace()->id)->where(fn ($q) => $user->isOwner() ? $q : $q->whereIn('domain_id', $ids))->latest('id')->limit(8)->get()
                ->map(fn (AuditLog $l) => ['id' => $l->id, 'summary' => $l->summary, 'level' => $l->level, 'at' => $l->created_at, 'user' => $l->user?->name]),
        ]);
    }

    /** @return array<string, mixed> comptage des envois faits par DomainPilot, pas de tout le compte Resend */
    private function mail(): array
    {
        $q = fn () => MailMessage::query()->where('workspace_id', $this->workspace()->id)->whereNotNull('remote_id');

        return [
            'connected' => $this->workspace()->connection('resend') !== null,
            'month' => $q()->where('created_at', '>=', now()->startOfMonth())->count(),
            // La journée Resend est comptée en UTC.
            'today' => $q()->where('created_at', '>=', now()->utc()->startOfDay())->count(),
        ];
    }
}
