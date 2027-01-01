<?php

namespace App\Application\Operations\Steps;

use App\Application\Audit;
use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Application\Previews\PreviewService;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\Host;
use App\Models\OperationStep;

/** Retire la route sur la plateforme. L'application et ses données ne sont jamais supprimées. */
final class DetachHost extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $api = Connectors::platform($this->connection($step, $domain));
        $id = (string) data_get($step->input, 'remote_id');
        [$type, $service] = [(string) data_get($step->input, 'service_type'), (string) data_get($step->input, 'service_id')];
        $still = collect($api->domains($type, $service))->contains(fn ($d) => $d['domainId'] === $id);
        if ($still) {
            $api->detach($type, $service, $id);
        }

        // L'inventaire ne se relit que toutes les heures : sans cela, la route retirée serait reproposée comme site à suivre.
        $connection = $this->connection($step, $domain)->refresh();
        $connection->update(['inventory' => ['services' => array_map(fn (array $s) => ['domains' => array_values(array_filter($s['domains'] ?? [], fn ($d) => $d['id'] !== $id))] + $s, (array) data_get($connection->inventory, 'services', []))] + (array) $connection->inventory]);

        // Ici et non à l'écran : une reprise en arrière-plan doit aussi retirer la fiche locale.
        if ($host = $domain->hosts()->where('connection_id', data_get($step->input, 'connection_id'))->where('remote_id', $id)->first()) {
            self::forget($host, $step->operation->user_id);
        }

        return Result::done(match (true) {
            ! $still => 'Route déjà absente.',
            $api::DEPLOY_TO_APPLY => 'Route retirée. L’application est intacte et répond encore à ce nom jusqu’à son prochain déploiement.',
            default => 'Route retirée. L’application est intacte.',
        });
    }

    /** Retire la route de DomainPilot, avec ses aperçus. */
    public static function forget(Host $host, ?int $userId): void
    {
        $domain = $host->domain;
        $name = $host->fqdn();
        $previews = app(PreviewService::class);
        $host->previews()->each(fn ($p) => $previews->delete($p));
        $host->delete();
        if ($domain->hosts()->where('target', '!=', 'none')->doesntExist() && $domain->state === 'active') {
            $domain->update(['state' => 'reserved']);
        }
        Audit::log($domain, 'host.detached', "{$name} détaché", $host->only('connection_id', 'remote_id', 'service_type', 'service_id'), userId: $userId);
    }
}
