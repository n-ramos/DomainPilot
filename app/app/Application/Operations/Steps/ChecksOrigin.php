<?php

namespace App\Application\Operations\Steps;

use App\Models\Domain;

/** Cloudflare ne doit être placé devant un site que si son serveur présente déjà un certificat valide. */
trait ChecksOrigin
{
    /** @param list<string>|null $names tous les sites si null @return array{host: string, error: string}|null premier certificat refusé */
    private function refusedOrigin(Domain $domain, ?array $names = null): ?array
    {
        foreach ($domain->hosts()->where('target', '!=', 'none')->when($names !== null, fn ($q) => $q->whereIn('name', $names))->get() as $host) {
            $host->setRelation('domain', $domain);
            if (! filter_var($host->address, FILTER_VALIDATE_IP)) {
                continue; // cible par nom : le fournisseur externe gère son certificat
            }
            $error = $this->http->originCertificateError($host->fqdn(), $host->address);
            if ($error !== null) {
                return ['host' => $host->fqdn(), 'error' => $error];
            }
        }

        return null;
    }
}
