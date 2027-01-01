<?php

namespace App\Jobs;

use App\Application\Discovery;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Connection;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Lecture seule : teste l'accès, relève les capacités et l'inventaire distant. */
final class SyncConnection implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 300;

    public function __construct(public int $connectionId) {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(): void
    {
        $c = Connection::find($this->connectionId);
        if (! $c || $c->status === 'disconnected') {
            return;
        }
        try {
            $api = Connectors::for($c);
            $seen = ['capabilities' => $api->test(), 'inventory' => $api->inventory(), 'status' => 'connected', 'last_error' => null, 'last_synced_at' => now()];
            if ($this->store($c, $seen)) {
                // La connexion reste valide même si le rapprochement échoue : l'erreur est journalisée.
                rescue(fn () => app(Discovery::class)->after($c));
            }
        } catch (ApiException $e) {
            // L'inventaire précédent reste visible, avec sa date.
            $this->store($c, ['status' => 'error', 'last_error' => $e->getMessage()]);
        } catch (Throwable $e) {
            report($e);
            $this->store($c, ['status' => 'error', 'last_error' => 'Réponse inattendue de '.Connectors::label($c->provider).'. Le détail est dans les journaux du serveur.']);
        }
    }

    /** Une connexion retirée pendant la lecture le reste. @param array<string, mixed> $values */
    private function store(Connection $c, array $values): bool
    {
        return DB::transaction(function () use ($c, $values): bool {
            $status = Connection::query()->whereKey($c->id)->lockForUpdate()->value('status');

            return $status !== null && $status !== 'disconnected' && $c->fill($values)->save();
        });
    }
}
