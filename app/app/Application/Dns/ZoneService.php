<?php

namespace App\Application\Dns;

use App\Application\Audit;
use App\Domain\Dns\Record;
use App\Domain\Dns\ZoneDiff;
use App\Domain\Dns\ZoneValidator;
use App\Infrastructure\Connectors\Connectors;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\Host;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Seul point d'écriture des zones, locales ou distantes. */
final class ZoneService
{
    public function for(Domain $domain): DnsZone
    {
        return $domain->zone()->firstOrCreate([], ['status' => 'local']);
    }

    /** @return list<Record> */
    public function local(DnsZone $zone): array
    {
        return $zone->records()->orderBy('id')->get()->map(fn (DnsRecord $r) => Record::make($r->attributesToArray()))->values()->all();
    }

    /** @return list<Record> état distant faisant foi, ou copie locale si aucun fournisseur n'est relié */
    public function current(DnsZone $zone): array
    {
        if (! $this->isRemote($zone)) {
            return $this->local($zone);
        }

        return Connectors::dns($zone->connection)->records((string) $zone->remote_id, $zone->domain->fqdn);
    }

    public function isRemote(DnsZone $zone): bool
    {
        return $zone->connection !== null && $zone->remote_id !== null;
    }

    /**
     * Le résultat tel que le fournisseur le gardera, avec les changements qui y mènent. L'accord porte sur ces valeurs :
     * une reprise reconnaît alors sa propre écriture. Les entrées non modifiées restent telles qu'elles ont été lues.
     *
     * @param  list<Record>  $current
     * @param  list<Record>  $target
     * @return array{0: list<array{op: 'create'|'update'|'delete', before: array<string, mixed>|null, after: array<string, mixed>|null}>, 1: list<Record>}
     */
    public function plan(DnsZone $zone, array $current, array $target): array
    {
        $target = ZoneDiff::apply($current, $this->settle($zone, $current, ZoneDiff::between($current, $target)));

        return [ZoneDiff::between($current, $target), $target];
    }

    /**
     * Les changements avec les valeurs que le fournisseur gardera. Si le TTL est commun à un nom et un type,
     * un TTL automatique reprend celui des voisines ; un autre TTL les change aussi, et le diff les montre.
     *
     * @template T of array{op: string, before: array<string, mixed>|null, after: array<string, mixed>|null}
     *
     * @param  list<Record>  $current
     * @param  list<T>  $changes
     * @return list<T|array{op: 'update', before: array<string, mixed>, after: array<string, mixed>}>
     */
    public function settle(DnsZone $zone, array $current, array $changes): array
    {
        if (! $this->isRemote($zone)) {
            return $changes;
        }
        $shared = Connectors::dns($zone->connection)::SHARED_TTL;
        $set = fn (Record $r) => $r->type.' '.$r->name;
        $gone = array_map(fn (array $c) => Record::make($c['before'])->key(), array_filter($changes, fn (array $c) => $c['before'] !== null));
        $others = array_filter($current, fn (Record $r) => ! in_array($r->key(), $gone, true));
        $ttl = [];
        foreach ($changes as $i => $c) {
            if ($c['after'] === null) {
                continue;
            }
            $r = Record::make($c['after']);
            if ($shared && $r->ttl === 1) {
                $r = $r->with(['ttl' => $ttl[$set($r)] ?? array_values(array_filter($others, fn (Record $o) => $set($o) === $set($r)))[0]->ttl ?? 1]);
            }
            $r = $this->stored($zone, $r);
            $ttl[$set($r)] = $r->ttl;
            $changes[$i]['after'] = $r->toArray();
        }
        if (! $shared) {
            return $changes;
        }
        foreach ($changes as $i => $c) {
            if ($c['after'] !== null) {
                $changes[$i]['after']['ttl'] = $ttl[$set(Record::make($c['after']))];
            }
        }
        foreach ($others as $o) {
            if ($o->ttl !== ($ttl[$set($o)] ?? $o->ttl)) {
                $changes[] = ['op' => 'update', 'before' => $o->toArray(), 'after' => $o->with(['ttl' => $ttl[$set($o)]])->toArray()];
            }
        }

        return $changes;
    }

    private function stored(DnsZone $zone, Record $r): Record
    {
        return $this->isRemote($zone) ? Connectors::dns($zone->connection)->stored($r) : $r;
    }

    /** Relit la zone distante. Renvoie vrai si elle avait été modifiée ailleurs. */
    public function sync(DnsZone $zone): bool
    {
        if (! $this->isRemote($zone)) {
            return false;
        }
        $records = $this->current($zone);
        $before = $this->local($zone);
        $drift = $zone->hash !== null && $zone->hash !== ZoneDiff::hash($records);
        if ($drift) {
            $this->snapshot($zone, 'Avant modification externe', $before);
            Audit::log($zone->domain, 'dns.drift', 'Modification externe détectée dans la zone', ['records' => count($before)], ['changes' => ZoneDiff::between($before, $records)], 'warning');
        }
        $this->store($zone, $records, $before);

        return $drift;
    }

    /** @param list<Record> $records @param list<Record> $known conserve l'origine des entrées déjà connues */
    private function store(DnsZone $zone, array $records, array $known = []): void
    {
        $origins = [];
        foreach ($known as $k) {
            $origins[$k->key()] = $k->origin;
        }
        DB::transaction(function () use ($zone, $records, $origins): void {
            // Le contrôle quotidien et une opération peuvent relire la même zone en même temps.
            DnsZone::whereKey($zone->id)->lockForUpdate()->first();
            $zone->records()->delete();
            foreach ($records as $r) {
                $zone->records()->create(['origin' => $r->origin !== 'manual' ? $r->origin : ($origins[$r->key()] ?? 'manual')] + $r->toArray());
            }
            $zone->update(['hash' => ZoneDiff::hash($records), 'synced_at' => now()]);
        });
        $zone->domain->refreshWaf();
    }

    /** @param list<Record>|null $records */
    public function snapshot(DnsZone $zone, string $reason, ?array $records = null, ?int $userId = null): void
    {
        $zone->versions()->create(['reason' => $reason, 'user_id' => $userId, 'records' => array_map(fn (Record $r) => $r->toArray(), $records ?? $this->local($zone))]);
        // ponytail: 50 versions conservées par zone, à rendre réglable si un historique plus long est utile.
        $zone->versions()->whereNotIn('id', $zone->versions()->latest('id')->limit(50)->pluck('id'))->delete();
    }

    /**
     * Valide le résultat : seules les erreurs introduites par la modification bloquent.
     *
     * @param  list<Record>  $before
     * @param  list<Record>  $after
     * @return list<array{level: string, code: string, message: string, record: string}>
     */
    public function newIssues(array $before, array $after): array
    {
        $old = array_map(fn ($i) => $i['code'].$i['record'], ZoneValidator::check($before));

        return array_values(array_filter(ZoneValidator::check($after), fn ($i) => ! in_array($i['code'].$i['record'], $old, true)));
    }

    /**
     * Applique un diff déjà approuvé. Reprise sûre : les changements déjà présents sont ignorés, et
     * toute autre différence avec l'état attendu ($targetHash) est traitée comme une dérive.
     *
     * @param  list<array{op: string, before: array<string, mixed>|null, after: array<string, mixed>|null}>  $changes
     */
    public function apply(DnsZone $zone, array $changes, string $targetHash, string $reason, ?int $userId = null): void
    {
        $current = $this->current($zone);
        $remaining = array_values(array_filter($changes, fn ($c) => ! $this->alreadyApplied($zone, $current, $c)));
        $target = ZoneDiff::apply($current, $remaining);
        if (ZoneDiff::hash($target) !== $targetHash) {
            $this->sync($zone);
            throw new ZoneDrift;
        }
        if ($remaining === []) {
            $this->store($zone, $current, $target);

            return;
        }
        foreach ($this->newIssues($current, $target) as $issue) {
            if ($issue['level'] === 'error') {
                throw new InvalidArgumentException($issue['message']);
            }
        }
        $this->snapshot($zone, $reason, $this->withOrigins($zone, $current), $userId);
        if ($this->isRemote($zone)) {
            $provider = Connectors::dns($zone->connection);
            // Suppressions d'abord : un CNAME ne peut pas être créé tant que l'ancienne entrée existe.
            usort($remaining, fn ($a, $b) => ($a['op'] === 'delete' ? 0 : 1) <=> ($b['op'] === 'delete' ? 0 : 1));
            try {
                foreach ($remaining as $change) {
                    $provider->applyChange((string) $zone->remote_id, $zone->domain->fqdn, $change);
                }
            } catch (Throwable $e) {
                rescue(fn () => $this->recordPartial($zone, $remaining, $target, $reason, $userId), report: false);
                throw $e;
            }
            $this->store($zone, $this->current($zone), $this->merge($this->local($zone), $target));
        } else {
            $this->store($zone, $target, $this->local($zone));
        }
        Audit::log($zone->domain, 'dns.update', 'Zone modifiée : '.$reason, ['changes' => array_column($remaining, 'before')], ['changes' => array_column($remaining, 'after')], userId: $userId);
    }

    /**
     * Écriture interrompue : ce qui est passé est relu et journalisé, sinon la lecture suivante l'attribuerait à quelqu'un d'autre.
     *
     * @param  list<array{op: string, before: array<string, mixed>|null, after: array<string, mixed>|null}>  $changes
     * @param  list<Record>  $target
     */
    private function recordPartial(DnsZone $zone, array $changes, array $target, string $reason, ?int $userId): void
    {
        $current = $this->current($zone);
        $done = array_values(array_filter($changes, fn ($c) => $this->alreadyApplied($zone, $current, $c)));
        if ($done === []) {
            return;
        }
        $this->store($zone, $current, $this->merge($this->local($zone), $target));
        Audit::log($zone->domain, 'dns.update', 'Zone modifiée en partie : '.$reason, ['changes' => array_column($done, 'before')], ['changes' => array_column($done, 'after')], 'warning', $userId);
    }

    /** @param list<Record> $a @param list<Record> $b @return list<Record> */
    private function merge(array $a, array $b): array
    {
        return [...$a, ...array_values(array_filter($b, fn (Record $r) => $r->origin !== 'manual'))];
    }

    /** @param list<Record> $records @return list<Record> */
    private function withOrigins(DnsZone $zone, array $records): array
    {
        $origins = [];
        foreach ($this->local($zone) as $r) {
            $origins[$r->key()] = $r->origin;
        }

        return array_map(fn (Record $r) => $r->with(['origin' => $origins[$r->key()] ?? $r->origin]), $records);
    }

    /** @param list<Record> $current @param array{op: string, before: array<string, mixed>|null, after: array<string, mixed>|null} $change */
    private function alreadyApplied(DnsZone $zone, array $current, array $change): bool
    {
        $find = fn (array $a) => array_values(array_filter($current, fn (Record $r) => $r->key() === Record::make($a)->key()));
        if ($change['op'] === 'delete') {
            return $find((array) $change['before']) === [];
        }
        $after = $this->stored($zone, Record::make((array) $change['after']));
        foreach ($find((array) $change['after']) as $r) {
            if ($r->proxied === $after->proxied && $r->ttl === $after->ttl && $r->comment === $after->comment) {
                return true;
            }
        }

        return false;
    }

    /** Route d'une plateforme dont l'adresse ne correspond pas à la zone. @param list<\App\Domain\Dns\Record> $records @return list<array<string, string>> */
    public function routeIssues(Domain $domain, array $records): array
    {
        $out = [];
        foreach ($domain->hosts->filter(fn (Host $h) => $h->hosted()) as $h) {
            if (! filter_var($h->address, FILTER_VALIDATE_IP) || $records === []) {
                continue;
            }
            $same = array_filter($records, fn ($r) => $r->name === $h->name && in_array($r->type, ['A', 'AAAA', 'CNAME'], true));
            if ($same === []) {
                $out[] = ['level' => 'warning', 'code' => 'route_missing', 'message' => "{$h->fqdn()} est routé dans ".Connectors::label($h->target).' mais absent de la zone.', 'record' => $h->name];
            } elseif (! array_filter($same, fn ($r) => $r->type === 'CNAME' || $r->content === $h->address)) {
                $out[] = ['level' => 'warning', 'code' => 'route_mismatch', 'message' => "{$h->fqdn()} pointe ailleurs que vers {$h->connection?->name} ({$h->address}).", 'record' => $h->name];
            }
        }

        return $out;
    }
}
