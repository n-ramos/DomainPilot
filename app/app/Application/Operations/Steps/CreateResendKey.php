<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\OperationStep;

/** Clé sending_access restreinte au domaine (paramètre domain_id), chiffrée dès réception. Jamais de clé plus large. */
final class CreateResendKey extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $mail = $domain->mailDomains()->where('fqdn', data_get($step->input, 'fqdn'))->firstOrFail();
        if ($mail->key_secret && ! data_get($step->input, 'rotate')) {
            return Result::done('Clé d’envoi déjà enregistrée.');
        }
        $name = mb_substr('DomainPilot '.$mail->fqdn, 0, 50);
        $lost = Result::action("Réponse de Resend perdue pendant la création de la clé. Supprime une éventuelle clé « {$name} » sans usage dans Resend, puis réessaie.");
        if ($step->submitted_at) {
            return $lost;
        }
        $step->update(['submitted_at' => now()]);
        try {
            $key = Connectors::resend($this->connection($step, $domain))->createSendingKey($name, (string) $mail->remote_id);
        } catch (ApiException $e) {
            if (in_array($e->kind, ['timeout', 'server'], true)) {
                return $lost;
            }
            $step->update(['submitted_at' => null]);
            throw $e;
        }
        $previous = $mail->key_id;
        $mail->update(['key_id' => $key['id'], 'key_secret' => $key['token']]);

        return Result::done($previous ? 'Nouvelle clé créée. Révoque l’ancienne après redéploiement.' : 'Clé d’envoi limitée au domaine créée.', $previous ? ['previous_key_id' => $previous] : []);
    }
}
