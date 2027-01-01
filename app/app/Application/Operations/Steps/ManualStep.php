<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Models\Domain;
use App\Models\OperationStep;

/** Étape hors API : l'utilisateur confirme, puis les étapes suivantes vérifient le résultat réel. */
final class ManualStep extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        return data_get($step->input, 'confirmed') ? Result::done('Confirmé manuellement.') : Result::action((string) data_get($step->input, 'instructions'), ['confirmable' => true]);
    }
}
