<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\OperationStep;

final class EnsureCloudflareZone extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $connection = $this->connection($step, $domain);
        $cf = Connectors::cloudflare($connection);
        $found = $cf->findZone($domain->fqdn);
        $remote = $found ?? $cf->createZone($domain->fqdn);

        $zone = $this->zones->for($domain);
        if ($zone->remote_id !== $remote['id'] && $zone->records()->exists()) {
            $this->zones->snapshot($zone, "Avant passage à {$connection->name}", userId: $step->operation->user_id);
        }
        $zone->update([
            'connection_id' => $connection->id, 'remote_id' => $remote['id'], 'status' => $remote['status'] === 'active' ? 'active' : 'pending',
            // Une zone déjà active chez Cloudflare fait autorité ; un domaine neuf n'a pas d'historique à préserver.
            'complete' => $zone->complete || $remote['status'] === 'active' || (bool) data_get($step->input, 'new_domain'),
            'hash' => null,
        ]);
        $domain->update(['dns_id' => $connection->id]);
        $this->zones->sync($zone->refresh());
        $domain->setService('cloudflare', $remote['status'] === 'active' ? 'active' : 'pending', $remote['status'] === 'active' ? null : 'Délégation à effectuer chez le registrar.', ['nameservers' => $remote['nameservers']]);

        return Result::done($found ? 'Zone existante réutilisée.' : 'Zone créée.', ['nameservers' => $remote['nameservers'], 'remote_status' => $remote['status']]);
    }
}
