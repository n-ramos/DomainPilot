<?php

namespace App\Application\Operations;

use App\Application\Dns\ZoneService;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\OperationStep;

/**
 * Une étape doit pouvoir être relancée à tout moment : elle relit l'état distant avant d'écrire.
 */
abstract class Step
{
    public function __construct(protected ZoneService $zones) {}

    abstract public function run(OperationStep $step, Domain $domain): Result;

    protected function connection(OperationStep $step, Domain $domain, string $key = 'connection_id'): Connection
    {
        // Filtre par espace : une étape ne peut pas viser la connexion d'un autre espace.
        return Connection::where('workspace_id', $domain->workspace_id)->findOrFail((int) data_get($step->input, $key));
    }

    /** Délai progressif, borné à une heure. */
    protected function backoff(OperationStep $step, int $base = 30): int
    {
        return min(3600, $base * 2 ** min(7, max(0, $step->attempts - 1)));
    }
}
