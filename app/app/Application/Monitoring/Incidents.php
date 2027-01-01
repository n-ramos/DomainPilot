<?php

namespace App\Application\Monitoring;

use App\Application\Audit;
use App\Application\Notifications\Notifier;
use App\Models\Domain;
use App\Models\Host;
use App\Models\Incident;
use Illuminate\Support\Facades\Cache;

/** Un seul incident ouvert par clé : une alerte à l'ouverture, une au rétablissement. */
final class Incidents
{
    public function __construct(private Notifier $notifier) {}

    public function open(Domain $domain, ?Host $host, string $kind, string $key, string $message): void
    {
        Cache::lock('incident:'.$key, 10)->block(5, function () use ($domain, $host, $kind, $key, $message): void {
            $open = Incident::where('dedupe_key', $key)->whereNull('resolved_at')->first();
            if ($open) {
                $open->update(['message' => mb_substr($message, 0, 250)]);

                return;
            }
            $incident = Incident::create(['domain_id' => $domain->id, 'host_id' => $host?->id, 'kind' => $kind, 'dedupe_key' => $key, 'message' => mb_substr($message, 0, 250), 'started_at' => now()]);
            Audit::log($domain, 'incident.opened', $message, level: $kind === 'down' ? 'error' : 'warning');
            if ($domain->wants('alerts')) {
                $this->notifier->send($domain, $kind === 'down' ? 'alert' : 'warning', 'Alerte · '.$domain->unicode, $message, 'incident:'.$incident->id.':open', self::url($incident));
            }
        });
    }

    public function resolve(string $key, string $message): void
    {
        $incident = Incident::where('dedupe_key', $key)->whereNull('resolved_at')->first();
        if (! $incident) {
            return;
        }
        $incident->update(['resolved_at' => now()]);
        Audit::log($incident->domain, 'incident.resolved', $message);
        if ($incident->domain->wants('alerts')) {
            $this->notifier->send($incident->domain, 'resolved', 'Rétabli · '.$incident->domain->unicode, $message, 'incident:'.$incident->id.':resolved', self::url($incident));
        }
    }

    private static function url(Incident $incident): string
    {
        return "/domaines/{$incident->domain_id}?onglet=".match ($incident->kind) {
            'down', 'certificate' => 'monitoring', 'dns' => 'zone', default => 'resume'
        };
    }
}
