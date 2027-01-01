<?php

namespace App\Jobs;

use App\Application\Previews\PreviewService;
use App\Models\Host;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Au plus un job par hôte et format, en attente ou en cours. */
final class CapturePreview implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public int $uniqueFor = 900;

    public function __construct(public int $hostId, public string $format)
    {
        $this->onQueue('previews');
    }

    public function uniqueId(): string
    {
        return "{$this->hostId}:{$this->format}";
    }

    public function handle(PreviewService $previews): void
    {
        $host = Host::with('domain')->find($this->hostId);
        if ($host && PreviewService::eligible($host)) {
            $previews->capture($host, $this->format);
        }
    }
}
