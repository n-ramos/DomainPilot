<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Domain extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['tags' => 'array', 'nameservers' => 'array', 'ds_records' => 'array', 'services' => 'array', 'privacy' => 'boolean', 'auto_renew' => 'boolean', 'expires_at' => 'datetime', 'archived_at' => 'datetime', 'purchase_price' => 'float', 'renewal_price' => 'float'];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Connection, $this> */
    public function registrar(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'registrar_id');
    }

    /** @return BelongsTo<Connection, $this> */
    public function dns(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'dns_id');
    }

    /** @return HasMany<Host, $this> */
    public function hosts(): HasMany
    {
        return $this->hasMany(Host::class)->orderByRaw("case when name = '@' then 0 else 1 end")->orderBy('name');
    }

    /** @return HasMany<ServiceState, $this> */
    public function serviceStates(): HasMany
    {
        return $this->hasMany(ServiceState::class);
    }

    /** @return HasMany<Operation, $this> */
    public function operations(): HasMany
    {
        return $this->hasMany(Operation::class);
    }

    /** @return HasMany<MailDomain, $this> */
    public function mailDomains(): HasMany
    {
        return $this->hasMany(MailDomain::class);
    }

    /** @return HasMany<Incident, $this> */
    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }

    /** @return HasMany<AuditLog, $this> */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    /** @return HasMany<MaintenanceWindow, $this> */
    public function maintenanceWindows(): HasMany
    {
        return $this->hasMany(MaintenanceWindow::class);
    }

    /** @return HasOne<DnsZone, $this> */
    public function zone(): HasOne
    {
        return $this->hasOne(DnsZone::class);
    }

    /** Noms attendus par la liaison de route. @return HasMany<MailDomain, $this> */
    public function mails(): HasMany
    {
        return $this->mailDomains();
    }

    /** @return HasMany<MaintenanceWindow, $this> */
    public function windows(): HasMany
    {
        return $this->maintenanceWindows();
    }

    /** Le trafic de cet hôte passe-t-il par le proxy Cloudflare ? null si aucune zone Cloudflare active ne permet de le dire. */
    public function proxied(Host $host): ?bool
    {
        if (! $this->zone?->onCloudflare() || $this->zone->status !== 'active' || $this->zone->synced_at === null) {
            return null;
        }
        $web = $this->zone->records->whereIn('type', ['A', 'AAAA', 'CNAME']);
        $own = $web->where('name', $host->name);
        $match = $own->isNotEmpty() ? $own : $web->where('name', '*');

        return $match->isNotEmpty() && $match->every(fn (DnsRecord $r) => (bool) $r->proxied);
    }

    /** @return array{level: string, proxied: int, sites: int} */
    public function protection(): array
    {
        $sites = $this->hosts->filter(fn (Host $h) => $h->hasSite());
        $on = $sites->filter(fn (Host $h) => $this->proxied($h) === true)->count();
        $level = match (true) {
            ! $this->zone?->onCloudflare() => preg_grep('/\.ns\.cloudflare\.com\.?$/i', $this->nameservers ?? []) ? 'elsewhere' : 'none',
            $this->zone->status !== 'active' => 'pending',
            $this->zone->synced_at === null => 'unknown',
            $sites->isEmpty() => 'idle',
            $on === $sites->count() => 'protected',
            default => $on > 0 ? 'partial' : 'dns',
        };

        return ['level' => $level, 'proxied' => $on, 'sites' => $sites->count()];
    }

    /** Une règle WAF ne protège que le trafic qui passe par le proxy : son état suit la zone, y compris après un changement fait chez Cloudflare. */
    public function refreshWaf(): void
    {
        $waf = $this->serviceStates()->where('service', 'waf')->whereIn('state', ['active', 'action_required'])->first();
        if (! $waf) {
            return;
        }
        $this->load(['hosts', 'zone.connection', 'zone.records']);
        ['level' => $level, 'proxied' => $on, 'sites' => $sites] = $this->protection();
        $covered = in_array($level, ['protected', 'partial'], true) || ($level === 'idle' && $this->zone?->records->contains('proxied', true));
        $waf->update(['state' => $covered ? 'active' : 'action_required', 'message' => match (true) {
            $level === 'partial' => "Sites protégés : {$on} sur {$sites}. Les autres ne passent pas par Cloudflare.",
            $covered => null,
            default => 'Règle en place mais sans effet : aucun site ne passe par Cloudflare.',
        }]);
    }

    public function wants(string $service): bool
    {
        return (bool) data_get($this->services, $service, false);
    }

    /** @param array<string, mixed> $data */
    public function setService(string $service, string $state, ?string $message = null, array $data = [], ?string $secret = null): ServiceState
    {
        $row = $this->serviceStates()->firstOrNew(['service' => $service]);
        $row->fill(['state' => $state, 'message' => $message, 'checked_at' => now(), 'data' => array_merge($row->data ?? [], $data)]);
        if ($secret !== null) {
            $row->secret = $secret;
        }
        $row->save();
        $this->unsetRelation('serviceStates');

        return $row;
    }

    public function service(string $service): ?ServiceState
    {
        return $this->serviceStates->firstWhere('service', $service);
    }

    /**
     * Le cloisonnement est appliqué ici et dans les policies : propriétaire de l'espace, ou membre du projet.
     *
     * @param  Builder<Domain>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $query->where('domains.workspace_id', $user->workspace()->id);
        if (! $user->isOwner()) {
            $query->whereIn('project_id', $user->projects()->select('projects.id'));
        }
    }
}
