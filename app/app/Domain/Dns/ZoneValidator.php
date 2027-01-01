<?php

namespace App\Domain\Dns;

/** Contrôles purs sur une zone. Une erreur bloque l'écriture, un avertissement informe. */
final class ZoneValidator
{
    /**
     * @param  list<Record>  $records
     * @return list<array{level: 'error'|'warning', code: string, message: string, record: string}>
     */
    public static function check(array $records): array
    {
        $issues = [];
        $add = function (string $level, string $code, string $message, Record $r) use (&$issues): void {
            $issues[] = ['level' => $level, 'code' => $code, 'message' => $message, 'record' => $r->type.' '.$r->name];
        };
        $byName = [];
        foreach ($records as $r) {
            foreach (self::recordErrors($r) as [$code, $message]) {
                $add('error', $code, $message, $r);
            }
            $byName[$r->name][] = $r;
        }
        foreach ($byName as $name => $group) {
            $seen = [];
            foreach ($group as $r) {
                if (isset($seen[$r->key()])) {
                    $add('error', 'duplicate', "Doublon : {$r->type} {$name} existe déjà avec cette valeur.", $r);
                }
                $seen[$r->key()] = true;
            }
            $cnames = array_values(array_filter($group, fn (Record $r) => $r->type === 'CNAME'));
            if ($cnames !== [] && count($group) > 1) {
                $add('error', 'cname_conflict', "Un CNAME ne peut pas cohabiter avec d'autres entrées sur « {$name} ».", $cnames[0]);
            }
            $spf = array_values(array_filter($group, fn (Record $r) => $r->type === 'TXT' && preg_match('/^"?v=spf1/i', $r->content)));
            if (count($spf) > 1) {
                $add('error', 'multiple_spf', "Plusieurs SPF sur « {$name} » : la norme n'en accepte qu'un, fusionne-les.", $spf[1]);
            }
            $dmarc = array_values(array_filter($group, fn (Record $r) => $r->type === 'TXT' && preg_match('/^"?v=DMARC1/i', $r->content)));
            if (count($dmarc) > 1) {
                $add('error', 'multiple_dmarc', "Plusieurs politiques DMARC sur « {$name} ».", $dmarc[1]);
            }
            $ns = array_filter($group, fn (Record $r) => $r->type === 'NS');
            if ($name !== '@' && $ns !== []) {
                foreach ($records as $r) {
                    if ($r->type !== 'NS' && ($r->name === $name || str_ends_with($r->name, '.'.$name))) {
                        $add('warning', 'delegated', "« {$name} » est délégué à d'autres serveurs : {$r->type} {$r->name} sera ignoré.", $r);
                    }
                }
            }
        }

        return $issues;
    }

    /** @return list<array{string, string}> */
    public static function recordErrors(Record $r): array
    {
        $e = [];
        if (! in_array($r->type, Record::TYPES, true)) {
            return [['type', "Type {$r->type} non pris en charge."]];
        }
        if ($r->name !== '@' && ! preg_match('/^(\*|(\*\.)?[_a-z0-9]([_a-z0-9-]*[_a-z0-9])?(\.[_a-z0-9]([_a-z0-9-]*[_a-z0-9])?)*)$/', $r->name)) {
            $e[] = ['name', "Nom « {$r->name} » invalide."];
        }
        if ($r->content === '') {
            $e[] = ['content', 'Valeur manquante.'];
        }
        // Un saut de ligne ajouterait une entrée cachée dans l'export BIND.
        if (preg_match('/[\x00-\x1f\x7f]/', $r->content)) {
            $e[] = ['content', 'Retire les sauts de ligne et caractères invisibles de la valeur.'];
        }
        if ($r->ttl !== 1 && ($r->ttl < 60 || $r->ttl > 2592000)) {
            $e[] = ['ttl', 'TTL attendu entre 60 secondes et 30 jours, ou automatique.'];
        }
        if ($r->proxied && ! $r->canBeProxied()) {
            $e[] = ['proxied', "« {$r->type} {$r->name} » ne peut pas passer par le proxy : la messagerie et les services restent en DNS seul."];
        }
        if (in_array($r->type, ['MX', 'SRV'], true) && ($r->priority === null || $r->priority < 0 || $r->priority > 65535)) {
            $e[] = ['priority', 'Priorité attendue entre 0 et 65535.'];
        }
        $host = '/^(?=.{1,253}$)([_a-z0-9]([_a-z0-9-]{0,61}[_a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/i';
        $bad = match ($r->type) {
            'A' => filter_var($r->content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? null : 'Adresse IPv4 invalide.',
            'AAAA' => filter_var($r->content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? null : 'Adresse IPv6 invalide.',
            'CNAME', 'NS' => preg_match($host, $r->content) && ! filter_var($r->content, FILTER_VALIDATE_IP) ? null : 'Indique un nom de domaine cible complet.',
            // « . » est le MX nul (RFC 7505).
            'MX' => $r->content === '.' || preg_match($host, $r->content) && ! filter_var($r->content, FILTER_VALIDATE_IP) ? null : 'La cible MX doit être un nom de domaine, pas une adresse IP.',
            'SRV' => preg_match('/^(\d{1,5}) (\d{1,5}) (\S+)$/', $r->content, $m) && $m[1] <= 65535 && $m[2] <= 65535 && preg_match($host, $m[3]) ? null : 'Format SRV attendu : poids port cible.',
            'CAA' => preg_match('/^(\d{1,3}) (issue|issuewild|issuemail|iodef) "([^"]*)"$/', $r->content, $m) && $m[1] <= 255 ? null : 'Format CAA attendu : 0 issue "letsencrypt.org".',
            default => null,
        };
        if ($bad !== null) {
            $e[] = ['content', $bad];
        }
        if ($r->type === 'SRV' && ! preg_match('/^_[a-z0-9-]+\._(tcp|udp|tls)(\.|$)/', $r->name)) {
            $e[] = ['name', 'Un nom SRV suit la forme _service._tcp.'];
        }

        return $e;
    }
}
