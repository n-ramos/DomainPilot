<?php

namespace App\Infrastructure\Net;

/** Résolution DNS publique. Classe non finale : remplacée par un double dans les tests et la démo. */
class DnsResolver
{
    /** @return list<string> adresses IPv4 et IPv6 */
    public function addresses(string $host): array
    {
        $rows = @dns_get_record($host.'.', DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $rows)));
    }

    /** @return list<string> */
    public function txt(string $host): array
    {
        return array_map(fn ($r) => (string) ($r['txt'] ?? ''), @dns_get_record($host.'.', DNS_TXT) ?: []);
    }

    /** @return list<string> */
    public function nameservers(string $host): array
    {
        $ns = array_map(fn ($r) => strtolower(rtrim((string) $r['target'], '.')), @dns_get_record($host.'.', DNS_NS) ?: []);
        sort($ns);

        return $ns;
    }
}
