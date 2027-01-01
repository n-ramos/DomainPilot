<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Resend\Resend;
use App\Models\Domain;
use App\Models\MailDomain;
use App\Models\OperationStep;

/** Réutilise le domaine s'il existe dans l'équipe, sinon le crée pour l'envoi seul. Relu à chaque reprise : pas de doublon après un délai dépassé. */
final class EnsureResendDomain extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $connection = $this->connection($step, $domain);
        if (! $connection->can('domains')) {
            return Result::action('La clé Resend ne permet que l’envoi. Crée le domaine et une clé limitée dans le tableau de bord Resend, puis saisis-la dans Messagerie.');
        }
        $resend = Connectors::resend($connection);
        $fqdn = (string) data_get($step->input, 'fqdn');
        $found = $resend->findDomain($fqdn);
        if (! $found) {
            $used = count($resend->domains());
            $limit = Resend::limits($connection)['domains'];
            if ($limit !== null && $used >= $limit) {
                return Result::action("Quota de domaines Resend atteint ({$used} sur {$limit}). Aucun domaine n’est supprimé et aucune offre n’est souscrite automatiquement.");
            }
        }
        $remote = $resend->domain($found['id'] ?? $resend->createDomain($fqdn, (string) data_get($step->input, 'region', 'eu-west-1'), data_get($step->input, 'return_path'))['id']);

        MailDomain::updateOrCreate(['domain_id' => $domain->id, 'fqdn' => $fqdn], [
            'remote_id' => $remote['id'], 'status' => $remote['status'], 'records' => $remote['records'] ?? [],
            'from_address' => data_get($step->input, 'from_address'), 'from_name' => data_get($step->input, 'from_name'), 'checked_at' => now(), 'last_error' => null,
        ]);

        return Result::done($found ? 'Domaine Resend existant associé.' : 'Domaine créé pour l’envoi uniquement.');
    }
}
