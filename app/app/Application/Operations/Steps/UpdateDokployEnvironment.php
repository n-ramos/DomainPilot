<?php

namespace App\Application\Operations\Steps;

use App\Application\EnvFile;
use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Domain\Fr;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\OperationStep;

/** Ne modifie que les clés choisies. Les valeurs secrètes sont relues dans le coffre au moment de l'écriture, jamais stockées dans l'étape. */
final class UpdateDokployEnvironment extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $host = $domain->hosts()->findOrFail((int) data_get($step->input, 'host_id'));
        $connection = $host->connection()->firstOrFail();
        $api = Connectors::platform($connection);
        $service = $api->service((string) $host->service_type, (string) $host->service_id);
        $current = (string) ($service['env'] ?? '');
        $values = EnvFile::resolve($domain, (array) data_get($step->input, 'keys'), $api::RAW_ENV);
        $next = EnvFile::set($current, $values);
        if ($next === $current) {
            return Result::done('Variables déjà à jour.');
        }
        // L'empreinte approuvée ne porte que sur les clés visées : une autre variable peut évoluer sans bloquer.
        if (EnvFile::fingerprint($current, array_keys($values)) !== data_get($step->input, 'fingerprint')) {
            return Result::fail('Ces variables ont changé dans '.Connectors::label($connection->provider).' depuis la prévisualisation. Refais le diff.');
        }
        $api->saveEnvironment((string) $host->service_type, $service, $next, $values);

        return Result::done(Fr::count(count($values), 'variable', 'enregistrée').'. Prises en compte au prochain déploiement.');
    }
}
