<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\OperationStep;

final class VerifyResendDomain extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $resend = Connectors::resend($this->connection($step, $domain));
        $mail = $domain->mailDomains()->where('fqdn', data_get($step->input, 'fqdn'))->firstOrFail();
        $remote = $resend->domain((string) $mail->remote_id);
        // Une demande par passage, espacée : la demande acceptée ne prouve pas la validation.
        if ($remote['status'] !== 'verified') {
            $resend->verifyDomain((string) $mail->remote_id);
            $remote = $resend->domain((string) $mail->remote_id);
        }
        $delay = $this->backoff($step, 60);
        $mail->update(['status' => $remote['status'], 'records' => $remote['records'] ?? $mail->records, 'checked_at' => now(), 'verify_attempts' => $step->attempts, 'next_check_at' => $remote['status'] === 'verified' ? null : now()->addSeconds($delay)]);
        if ($remote['status'] === 'verified') {
            return Result::done('SPF et DKIM validés par Resend.');
        }
        $failed = collect($remote['records'] ?? [])->where('status', 'failed')->map(fn ($r) => $r['record'].' '.$r['name'])->implode(', ');
        if ($step->started_at->lt(now()->subDays(3))) {
            return Result::action('Validation non obtenue après 72 heures.'.($failed ? " En échec : {$failed}." : ''));
        }

        return Result::wait($failed ? "Entrées non reconnues pour le moment : {$failed}." : 'Vérification demandée, propagation DNS en cours.', $delay);
    }
}
