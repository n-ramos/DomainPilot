<?php

namespace App\Jobs;

use App\Application\Monitoring\Checker;
use App\Models\Host;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class CheckHost implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public int $uniqueFor = 300;

    public function __construct(public int $hostId)
    {
        $this->onQueue('monitoring');
    }

    public function uniqueId(): string
    {
        return (string) $this->hostId;
    }

    public function handle(Checker $checker): void
    {
        $host = Host::with('domain')->find($this->hostId);
        if ($host?->monitor_enabled && $host->hasSite()) {
            $checker->host($host);
        }
    }
}
