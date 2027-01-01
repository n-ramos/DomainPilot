<?php

namespace App\Application\Notifications;

use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Models\MailDomain;
use App\Models\MailMessage;

/** Envoi par la clé limitée du domaine. La clé d'administration n'envoie jamais. Le contenu n'est pas journalisé. */
final class Mailer
{
    public function send(MailDomain $mail, string $kind, string $to, string $subject, string $text, string $key): MailMessage
    {
        if ($mail->status !== 'verified' || ! $mail->key_secret || ! $mail->from_address) {
            throw new ApiException('invalid', 'Domaine d’envoi non vérifié ou clé dédiée absente.');
        }
        if (! str_ends_with(strtolower($mail->from_address), '@'.$mail->fqdn)) {
            throw new ApiException('invalid', "L’expéditeur doit appartenir à {$mail->fqdn}.");
        }
        $message = MailMessage::firstOrCreate(['idempotency_key' => $key], ['workspace_id' => $mail->domain->workspace_id, 'mail_domain_id' => $mail->id, 'kind' => $kind, 'recipient' => $to]);
        if ($message->remote_id) {
            return $message;
        }
        // Resend déduplique la clé pendant 24 h : au-delà, un délai ambigu n'est plus rejoué.
        if ($message->created_at->lt(now()->subHours(23))) {
            $message->update(['status' => 'unknown', 'error' => 'Résultat inconnu, envoi non rejoué après 24 h.']);

            return $message;
        }
        $connection = $mail->domain->workspace->connections()->where('provider', 'resend')->firstOrFail();
        $from = $mail->from_name ? sprintf('%s <%s>', str_replace(['<', '>', '"', "\r", "\n"], '', $mail->from_name), $mail->from_address) : $mail->from_address;
        try {
            $id = Connectors::resend($connection)->withSendingKey($mail->key_secret)->send($from, $to, $subject, $text, $key);
            $message->update(['remote_id' => $id, 'status' => 'accepted', 'error' => null]);
        } catch (ApiException $e) {
            $message->update(['status' => $e->transient() ? 'pending' : 'failed', 'error' => mb_substr($e->getMessage(), 0, 250)]);
            throw $e;
        }

        return $message;
    }
}
