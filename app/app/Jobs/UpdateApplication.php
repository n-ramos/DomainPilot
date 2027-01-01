<?php

namespace App\Jobs;

use App\Application\Update;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Dokploy\Dokploy;
use App\Models\Connection;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Sauvegarde la base, puis demande un seul déploiement. Rien n'est relancé : le résultat se lit chez Dokploy. */
final class UpdateApplication implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 280;

    public function __construct(public int $connectionId, public string $composeId, public ?string $version) {}

    public function handle(): void
    {
        if (! Update::claim()) {
            return;
        }
        $api = new Dokploy(Connection::findOrFail($this->connectionId));
        try {
            $service = $api->service('compose', $this->composeId);
            if (! $backup = Update::backupId($service)) {
                $this->stop('Aucune sauvegarde de la base n’est réglée dans Dokploy. Rien n’a été installé.');

                return;
            }
            if (Update::latest($service)[0] !== $this->version) {
                $this->stop('La version publiée a changé ou ne se lit plus depuis ton accord. Vérifie à nouveau avant d’installer.');

                return;
            }
            $api->backupCompose($backup);
            $previous = collect($api->deployments('compose', $this->composeId))->sortByDesc('createdAt')->first()['deploymentId'] ?? null;
        } catch (ApiException $e) {
            $this->stop('Rien n’a été installé. '.$e->getMessage());

            return;
        }
        // Écrit avant l'envoi : le déploiement arrête ce processus.
        Update::put(['status' => 'deploying', 'previous' => $previous]);
        try {
            $api->deployCompose($this->composeId, 'DomainPilot '.$this->version);
        } catch (ApiException $e) {
            if (! in_array($e->kind, ['timeout', 'server'], true)) {
                $this->stop('Dokploy a refusé le déploiement. '.$e->getMessage());
            }
            // Réponse perdue : la demande est peut-être partie, l'écran suit les déploiements.
        }
    }

    public function failed(?Throwable $e): void
    {
        // Déploiement déjà demandé : son résultat se lit chez Dokploy.
        if (in_array(data_get(Update::state(), 'status'), ['deploying', 'done'], true)) {
            return;
        }
        $this->stop('La mise à jour s’est interrompue. Vérifie les déploiements dans Dokploy avant de recommencer.');
    }

    private function stop(string $message): void
    {
        Update::put(['status' => 'failed', 'message' => $message]);
    }
}
