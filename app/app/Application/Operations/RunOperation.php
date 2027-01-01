<?php

namespace App\Application\Operations;

use App\Models\Operation;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Le job ne transporte qu'un identifiant : aucun secret dans la file.
 * L'exclusivité vient du verrou par domaine pris par Runner, pas de la file.
 */
final class RunOperation implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public function __construct(public string $operationId)
    {
        $this->onQueue('operations');
    }

    public function handle(Runner $runner): void
    {
        if (! $operation = Operation::find($this->operationId)) {
            return;
        }
        try {
            $runner->run($operation);
        } catch (LockTimeoutException) {
            $this->release(15);
        }
    }
}
