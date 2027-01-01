<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Models\Domain;
use App\Models\OperationStep;

/** Active la capture. La première part une fois l'hôte vu disponible en HTTPS par le planificateur. */
final class EnablePreviews extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $names = (array) data_get($step->input, 'hosts', ['@']);
        $n = $domain->hosts()->where('target', '!=', 'none')->whereNull('redirect_to')->whereIn('name', $names)->update(['preview_enabled' => true, 'next_preview_at' => now()]);

        return Result::done($n ? 'Première capture planifiée.' : 'Aucun hôte web à capturer.');
    }
}
