<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\OperationStep;

final class WaitForDelegation extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $zone = $this->zones->for($domain);
        if ($zone->connection?->provider !== 'cloudflare' || ! $zone->remote_id) {
            return Result::fail('Aucune zone Cloudflare à surveiller.');
        }
        if (Connectors::cloudflare($zone->connection)->zoneStatus($zone->remote_id) !== 'active') {
            return $step->started_at->lt(now()->subDays(3))
                ? Result::action('La délégation n’est toujours pas visible après 72 heures. Vérifie les serveurs de noms chez le registrar.')
                : Result::wait('Propagation en cours. Elle peut prendre jusqu’à 48 heures.', $this->backoff($step, 60));
        }
        $zone->update(['status' => 'active', 'complete' => true]);
        $domain->setService('cloudflare', 'active');

        return Result::done('Cloudflare fait autorité.');
    }
}
