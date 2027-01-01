<?php

namespace App\Infrastructure\Demo;

use App\Infrastructure\Net\DnsResolver;

/** Résout uniquement le domaine réservé .test ; le reste suit la résolution réelle. */
final class DemoResolver extends DnsResolver
{
    public function addresses(string $host): array
    {
        if (! str_ends_with($host, '.test')) {
            return parent::addresses($host);
        }

        // Adresse publique quelconque : la requête est interceptée avant le réseau.
        return (array) (Simulator::state()['sites'][$host]['ips'] ?? ['1.1.1.1']);
    }

    public function txt(string $host): array
    {
        return str_ends_with($host, '.test') ? Simulator::published('TXT', $host) : parent::txt($host);
    }

    public function nameservers(string $host): array
    {
        if (! str_ends_with($host, '.test')) {
            return parent::nameservers($host);
        }
        $ns = Simulator::state()['registrar'][$host]['ns'] ?? [];
        sort($ns);

        return $ns;
    }
}
