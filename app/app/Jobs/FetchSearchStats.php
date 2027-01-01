<?php

namespace App\Jobs;

use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\SearchStat;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class FetchSearchStats implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(public int $domainId, public int $days) {}

    public function uniqueId(): string
    {
        return "{$this->domainId}:{$this->days}";
    }

    public function handle(): void
    {
        $domain = Domain::find($this->domainId);
        $state = $domain?->service('search_console');
        $connection = $state ? Connection::where('workspace_id', $domain->workspace_id)->find(data_get($state->data, 'connection_id')) : null;
        if (! $connection) {
            return;
        }
        // Google consolide ses données avec deux à trois jours de retard.
        $end = now()->subDays(3);
        $start = $end->subDays($this->days - 1);
        $d = fn ($x) => $x->toDateString();
        try {
            $g = Connectors::google($connection);
            $zero = ['clicks' => 0, 'impressions' => 0, 'ctr' => null, 'position' => null];
            $data = [
                'from' => $d($start), 'to' => $d($end),
                'current' => $g->analytics($domain->fqdn, $d($start), $d($end))[0] ?? $zero,
                'previous' => $g->analytics($domain->fqdn, $d($start->subDays($this->days)), $d($start->subDay()))[0] ?? $zero,
                'queries' => $g->analytics($domain->fqdn, $d($start), $d($end), ['query']),
                'pages' => $g->analytics($domain->fqdn, $d($start), $d($end), ['page']),
                'series' => $g->analytics($domain->fqdn, $d($start), $d($end), ['date'], $this->days),
            ];
            SearchStat::updateOrCreate(['domain_id' => $domain->id, 'days' => $this->days], ['data' => $data, 'fetched_at' => now()]);
            $domain->setService('search_console', 'active');
        } catch (ApiException $e) {
            if (! $e->transient()) {
                $domain->setService('search_console', 'error', $e->getMessage());
                if ($e->kind === 'auth') {
                    $connection->update(['status' => 'error', 'last_error' => $e->getMessage()]);
                }
            }
        }
    }
}
