<?php

namespace App\Infrastructure\Connectors;

/**
 * Plateforme qui héberge des applications. La clé du fournisseur est aussi la valeur de hosts.target.
 * inventory() renvoie « servers » et « services », voir Dokploy.
 */
interface Platform
{
    /** Vrai si un même nom ne peut pas être servi par deux applications. */
    public const EXCLUSIVE = false;

    /** Vrai si un changement de route attend le déploiement suivant, quel que soit le type de service. */
    public const DEPLOY_TO_APPLY = false;

    /** Vrai si les variables sont des valeurs brutes, sans les guillemets d'un fichier .env. */
    public const RAW_ENV = false;

    /** Ce que l'API ne sait pas faire pour cette route, ou null. @param array<string, mixed> $route route du plan */
    public function refusal(array $route): ?string;

    /** @return list<array<string, mixed>> domainId, host, path, port, https, certificateType, serviceName ; « port_hidden » si l'API tait le port */
    public function domains(string $type, string $id): array;

    /**
     * Crée la route, ou remplace celle que domains() a renvoyée. Les autres routes du service ne changent pas.
     *
     * @param  array<string, mixed>  $route  host, path, port, https, certificateType, serviceName
     * @param  array<string, mixed>|null  $existing
     * @return ?string identifiant de la route
     */
    public function attach(string $type, string $id, array $route, ?array $existing): ?string;

    public function detach(string $type, string $id, string $domainId): void;

    /** @return list<string> */
    public function composeServices(string $id): array;

    /** @return list<array<string, mixed>>|null deploymentId, title, status (done, error, running), createdAt ; null si l'API ne les suit pas */
    public function deployments(string $type, string $id): ?array;

    public function redeploy(string $type, string $id): void;

    /** @return array<string, mixed> dont « env », une ligne CLÉ=valeur par variable */
    public function service(string $type, string $id): array;

    /**
     * @param  array<string, mixed>  $service  réponse de service()
     * @param  string  $env  bloc complet après modification
     * @param  array<string, string>  $values  variables modifiées seulement
     */
    public function saveEnvironment(string $type, array $service, string $env, array $values): void;
}
