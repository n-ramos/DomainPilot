<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Domain\Fr;
use App\Models\Domain;
use App\Models\OperationStep;

final class EnableMonitoring extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        // Sur un domaine déjà surveillé, seuls les nouveaux hôtes sont visés : un arrêt fait à la main est respecté.
        $names = data_get($step->input, 'names');
        $n = $domain->hosts()->where('target', '!=', 'none')->when($names, fn ($q) => $q->whereIn('name', $names))->update(['monitor_enabled' => true, 'next_check_at' => now()]);

        return Result::done($n ? Fr::count($n, 'hôte', 'surveillé').'.' : 'Aucun hôte web : expiration et DNS surveillés.');
    }
}
