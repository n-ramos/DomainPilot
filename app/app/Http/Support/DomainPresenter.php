<?php

namespace App\Http\Support;

use App\Application\Monitoring\Uptime;
use App\Models\Check;
use App\Models\Domain;
use App\Models\Host;
use App\Models\Preview;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Vues de lecture des domaines. Ne lit que des données locales : aucun appel fournisseur au rendu. */
final class DomainPresenter
{
    /** @return Builder<Domain> */
    public static function query(User $user, Request $r): Builder
    {
        $q = Domain::query()->visibleTo($user);
        $status = $r->string('statut')->toString();
        $status === 'archived' ? $q->whereNotNull('archived_at') : $q->whereNull('archived_at');
        match ($status) {
            'incident' => $q->whereHas('incidents', fn ($i) => $i->whereNull('resolved_at')),
            'active', 'pending', 'reserved' => $q->where('state', $status),
            'expiring' => $q->whereBetween('expires_at', [now(), now()->addDays(60)]),
            default => null,
        };
        if ($s = trim($r->string('q')->toString())) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($w) => $w->whereLike('fqdn', $like)->orWhereLike('unicode', $like)->orWhereLike('client', $like)->orWhereHas('project', fn ($p) => $p->whereLike('name', $like))
                ->orWhereHas('hosts', fn ($h) => $h->whereRaw("(hosts.name || '.' || domains.fqdn) ilike ?", [$like])));
        }
        if ($r->filled('projet')) {
            $q->where('project_id', $r->integer('projet'));
        }
        if ($r->filled('registrar')) {
            $r->string('registrar')->toString() === 'externe' ? $q->whereNull('registrar_id') : $q->where('registrar_id', $r->integer('registrar'));
        }
        if ($r->filled('serveur')) {
            $q->whereHas('hosts', fn ($h) => $h->where('connection_id', $r->integer('serveur')));
        }
        if ($r->filled('mail')) {
            $r->string('mail')->toString() === 'oui' ? $q->has('mailDomains') : $q->doesntHave('mailDomains');
        }
        if (in_array($service = $r->string('service')->toString(), ['cloudflare', 'turnstile', 'waf', 'dnssec', 'search_console', 'monitoring', 'preview'], true)) {
            $q->where('services->'.$service, true);
        }

        return $q->with(['project', 'registrar', 'hosts.connection', 'serviceStates', 'mailDomains', 'zone.connection', 'zone.records', 'incidents' => fn ($i) => $i->whereNull('resolved_at')])->orderBy('fqdn');
    }

    /** @param iterable<Domain> $domains @return list<array<string, mixed>> */
    public static function cards(iterable $domains): array
    {
        $domains = Collection::make($domains);
        $hosts = $domains->flatMap->hosts->filter(fn (Host $h) => $h->hasSite());
        $ids = $hosts->pluck('id')->values()->all();
        $uptime = Uptime::percent($ids);
        $bars = Uptime::bars($ids);
        $certs = self::certificates($ids);
        $previews = self::latest($ids);

        return $domains->map(function (Domain $d) use ($uptime, $bars, $certs, $previews): array {
            $sites = $d->hosts->filter(fn (Host $h) => $h->hasSite());
            $main = $sites->first();
            $monitored = $sites->pluck('id')->intersect($uptime->keys());
            $ssl = $sites->map(fn (Host $h) => $certs[$h->id] ?? null)->filter()->min();
            $down = $d->incidents->firstWhere('kind', 'down');
            $shown = $sites->first(fn (Host $h) => isset($previews[$h->id]['desktop']));

            return [
                'id' => $d->id, 'fqdn' => $d->fqdn, 'unicode' => $d->unicode, 'project' => $d->project?->only('id', 'name'), 'client' => $d->client,
                'profile' => $d->profile, 'environment' => $d->environment, 'tags' => $d->tags ?? [], 'state' => $d->state, 'archived' => $d->archived_at !== null,
                'registrar' => $d->registrar->name ?? $d->registrar_label ?? 'Externe',
                'server' => $main?->connection?->name, 'service' => $main->service_label ?? $main?->address,
                'hosts' => $d->hosts->count(), 'sites' => $sites->count(), 'unmonitored' => $sites->where('monitor_enabled', false)->count(),
                'health' => $down ? 'down' : ($monitored->isEmpty() ? 'unknown' : 'up'),
                'incident' => $d->incidents->first()?->message, 'incidents' => $d->incidents->count(),
                'uptime' => $monitored->isEmpty() ? null : round((float) $monitored->avg(fn ($id) => $uptime[$id]), 2),
                'bars' => $main ? $bars[$main->id] : [],
                'ssl_expires_at' => $ssl,
                'mail' => $d->mailDomains->first()?->status,
                'protection' => $d->protection(),
                'services' => collect(['cloudflare', 'https_strict', 'waf', 'dnssec', 'turnstile', 'search_console'])->mapWithKeys(fn ($s) => [$s => $d->service($s)?->state])->filter()->all(),
                'expires_at' => $d->expires_at, 'auto_renew' => $d->auto_renew, 'renewal_price' => $d->renewal_price, 'currency' => $d->currency,
                'preview' => $shown ? self::preview($previews[$shown->id]['desktop']) : null,
                'preview_mobile' => $shown && isset($previews[$shown->id]['mobile']) ? self::preview($previews[$shown->id]['mobile']) : null,
            ];
        })->values()->all();
    }

    /** @param list<int> $ids @return Collection<int, string> dernière date de certificat relevée */
    public static function certificates(array $ids): Collection
    {
        return Check::query()->whereIn('host_id', $ids)->whereNotNull('certificate_expires_at')->where('checked_at', '>', now()->subDays(7))
            ->selectRaw('distinct on (host_id) host_id, certificate_expires_at')->orderBy('host_id')->orderByDesc('checked_at')->get()
            ->mapWithKeys(fn ($c) => [$c->host_id => $c->certificate_expires_at?->toIso8601String()]);
    }

    /** @param list<int> $ids @return array<int, array<string, Preview>> dernière capture valide par format */
    public static function latest(array $ids): array
    {
        $out = [];
        foreach (Preview::query()->whereIn('host_id', $ids)->where('status', 'success')->selectRaw('distinct on (host_id, format) *')->orderBy('host_id')->orderBy('format')->orderByDesc('id')->get() as $p) {
            $out[$p->host_id][$p->format] = $p;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function preview(Preview $p): array
    {
        return [
            'id' => $p->id, 'format' => $p->format, 'captured_at' => $p->captured_at, 'render_ms' => $p->render_ms, 'reference' => $p->reference,
            'diff_percent' => $p->diff_percent === null ? null : (float) $p->diff_percent, 'has_diff' => $p->diff_file !== null,
            'image' => route('previews.image', [$p, 'image']), 'thumb' => route('previews.image', [$p, 'thumb']),
        ];
    }
}
