<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Models\Domain;
use App\Models\OperationStep;

final class ApplyZoneChanges extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $zone = $this->zones->for($domain);
        $this->zones->apply($zone, (array) data_get($step->input, 'changes'), (string) data_get($step->input, 'target_hash'), (string) data_get($step->input, 'reason', 'Modification de la zone'), $step->operation->user_id);

        return Result::done($this->zones->isRemote($zone) ? 'Zone mise à jour chez '.$zone->connection->name.'.' : 'Inventaire local mis à jour. À reporter chez ton DNS externe.');
    }
}
