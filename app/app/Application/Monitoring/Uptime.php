<?php

namespace App\Application\Monitoring;

use App\Models\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class Uptime
{
    /** Pourcentage par hôte sur les 30 derniers jours, aujourd'hui compris ; absent si rien n'a été mesuré. Maintenance et statuts inconnus exclus. @param list<int> $hostIds @return Collection<int, float> */
    public static function percent(array $hostIds): Collection
    {
        return self::days($hostIds, 30)->groupBy('host_id')->selectRaw('host_id as k, 100.0 * sum(up) / sum(total) as pct')->pluck('pct', 'k')->map(fn ($v) => round((float) $v, 2));
    }

    /** Pourcentage par jour, tous hôtes confondus. @param list<int> $hostIds @return Collection<string, float> */
    public static function daily(array $hostIds, int $days = 14): Collection
    {
        return self::days($hostIds, $days)->groupBy('day')->orderBy('day')->selectRaw('day as k, 100.0 * sum(up) / sum(total) as pct')->pluck('pct', 'k')->map(fn ($v) => round((float) $v, 2));
    }

    /** @param list<int> $hostIds */
    private static function days(array $hostIds, int $days): Builder
    {
        return DB::table('check_days')->whereIn('host_id', $hostIds)->where('day', '>', now()->subDays($days)->toDateString());
    }

    /** Dernières 24 heures, à la minute près : pourcentage et latence moyenne. @param list<int> $hostIds @return Collection<int, array{pct: float|null, ms: int|null}> */
    public static function lastDay(array $hostIds): Collection
    {
        return Check::query()->whereIn('host_id', $hostIds)->where('checked_at', '>', now()->subDay())->groupBy('host_id')
            ->selectRaw("host_id, 100.0 * count(*) filter (where status = 'up' and not maintenance) / nullif(count(*) filter (where status in ('up', 'down') and not maintenance), 0) as pct, avg(latency_ms) as ms")
            ->toBase()->get()->mapWithKeys(fn ($r) => [(int) $r->host_id => ['pct' => $r->pct === null ? null : round((float) $r->pct, 2), 'ms' => $r->ms === null ? null : (int) round((float) $r->ms)]]);
    }

    /**
     * Frise : une case par tranche, « down » l'emporte, null si aucune mesure.
     *
     * @param  list<int>  $hostIds
     * @return array<int, list<string|null>>
     */
    public static function bars(array $hostIds, int $slots = 24, int $minutes = 60): array
    {
        $start = now()->subMinutes($slots * $minutes);
        $rows = Check::query()->whereIn('host_id', $hostIds)->where('checked_at', '>', $start)
            ->selectRaw('host_id, floor(extract(epoch from (checked_at - ?::timestamp)) / ?) as slot, bool_or(status = \'down\' and not maintenance) as down, bool_or(maintenance) as maintenance, bool_or(status = \'up\') as up', [$start->format('Y-m-d H:i:s'), $minutes * 60])
            ->groupBy('host_id', 'slot')->get();
        $out = array_fill_keys($hostIds, array_fill(0, $slots, null));
        foreach ($rows as $r) {
            $slot = min($slots - 1, max(0, (int) $r->getAttribute('slot')));
            $out[$r->host_id][$slot] = $r->getAttribute('down') ? 'down' : ($r->getAttribute('maintenance') ? 'maintenance' : ($r->getAttribute('up') ? 'up' : 'unknown'));
        }

        return $out;
    }

    /** Latence moyenne par tranche. @param list<int> $hostIds @return array<int, list<array{at: string, ms: int}>> */
    public static function latency(array $hostIds, int $hours = 24): array
    {
        $bucket = max(300, intdiv($hours * 3600, 96));

        return Check::query()->whereIn('host_id', $hostIds)->where('checked_at', '>=', now()->subHours($hours))->whereNotNull('latency_ms')
            ->selectRaw('host_id, to_timestamp(floor(extract(epoch from checked_at) / ?) * ?) at time zone \'UTC\' as at, round(avg(latency_ms)) as ms', [$bucket, $bucket])
            ->groupBy('host_id', 'at')->orderBy('at')->toBase()->get()->groupBy('host_id')->map(fn ($rows) => $rows->map(fn ($r) => ['at' => (string) $r->at, 'ms' => (int) $r->ms])->values()->all())->all();
    }
}
