<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Domain\Dns\Record;
use App\Models\Domain;
use App\Models\OperationStep;

/** Publie les seules entrées d'envoi fournies par Resend, après approbation du diff exact. */
final class PublishResendRecords extends EnsureRecords
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $mail = $domain->mailDomains()->where('fqdn', data_get($step->input, 'fqdn'))->firstOrFail();
        $wanted = self::records($mail->records ?? [], $mail->fqdn, $domain->fqdn);
        foreach ($wanted as $r) {
            if ($r->name === '@' && ($r->type === 'MX' || preg_match('/^v=(spf1|DMARC1)/i', $r->content))) {
                return Result::action('Resend propose une entrée à la racine qui toucherait ta réception ou ton SPF. Choisis un sous-domaine de retour dédié.', ['copy' => [$r->toArray()]]);
            }
        }

        return $this->ensure($step, $domain, $wanted, review: true);
    }

    /** @param list<array<string, mixed>> $rows @return list<Record> */
    public static function records(array $rows, string $mailFqdn, string $zone): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! in_array($row['record'] ?? '', ['SPF', 'DKIM'], true)) {
                continue; // réception et suivi exclus
            }
            // Resend donne des noms relatifs au domaine d'envoi ou déjà complets selon les cas.
            $name = strtolower(rtrim((string) $row['name'], '.'));
            if ($name !== $mailFqdn && ! str_ends_with($name, '.'.$zone)) {
                $label = $mailFqdn === $zone ? '' : substr($mailFqdn, 0, -strlen($zone) - 1);
                $name = $label !== '' && ($name === $label || str_ends_with($name, '.'.$label)) ? $name.'.'.$zone : $name.'.'.$mailFqdn;
            }
            $out[] = Record::make(['type' => $row['type'], 'name' => $name, 'content' => $row['value'], 'ttl' => is_numeric($row['ttl'] ?? null) ? $row['ttl'] : 1, 'priority' => $row['priority'] ?? null, 'proxied' => false, 'origin' => 'resend'], $zone);
        }

        return $out;
    }
}
