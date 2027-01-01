<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\OperationStep;

final class RedeployService extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $host = $domain->hosts()->findOrFail((int) data_get($step->input, 'host_id'));
        $connection = $host->connection()->firstOrFail();
        $api = Connectors::platform($connection);
        $label = Connectors::label($connection->provider);
        $list = $api->deployments((string) $host->service_type, (string) $host->service_id);
        $deployment = collect($list)->sortByDesc('createdAt')->first();
        if (! $step->submitted_at) {
            $step->update(['submitted_at' => now(), 'output' => ['previous' => $deployment['deploymentId'] ?? null] + ($step->output ?? [])]);
            try {
                $api->redeploy((string) $host->service_type, (string) $host->service_id);
            } catch (ApiException $e) {
                if (! in_array($e->kind, ['timeout', 'server'], true)) {
                    $step->update(['submitted_at' => null]); // refus explicite : rien n'a été lancé
                }
                throw $e;
            }

            return $list === null ? Result::done("Redéploiement demandé. L’API de {$label} ne suit pas ce type de service : vérifie le résultat dans son interface.") : Result::wait('Redéploiement demandé.', 15);
        }
        if ($list === null) {
            return Result::action("{$label} n’a pas confirmé le redéploiement et son API ne le suit pas. Vérifie-le dans son interface.");
        }
        if (! $deployment || $deployment['deploymentId'] === data_get($step->output, 'previous')) {
            return $step->attempts > 10 ? Result::action("{$label} n’affiche pas de nouveau déploiement. Vérifie-le dans son interface.") : Result::wait('En attente du déploiement.', 15);
        }
        if ($deployment['status'] === 'done') {
            $domain->hosts()->where('preview_enabled', true)->where('service_id', $host->service_id)->update(['next_preview_at' => now()]);

            return Result::done('Déploiement terminé.');
        }

        return $deployment['status'] === 'error' ? Result::fail("Le déploiement a échoué dans {$label}. Consulte ses journaux.") : Result::wait('Déploiement en cours.', 15);
    }
}
