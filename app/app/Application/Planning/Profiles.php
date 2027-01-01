<?php

namespace App\Application\Planning;

/** Réglages de départ par type de projet. Tout reste modifiable. */
final class Profiles
{
    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $none = ['cloudflare' => false, 'https_strict' => false, 'waf' => false, 'dnssec' => false, 'turnstile' => false, 'search_console' => false, 'monitoring' => true, 'alerts' => true, 'preview' => false];
        $web = ['cloudflare' => true, 'https_strict' => true, 'waf' => true] + $none;
        $p = fn (string $id, string $label, string $hint, array $services, array $hosts, bool $mail = false, string $env = 'production') => ['id' => $id, 'label' => $label, 'hint' => $hint, 'services' => $services, 'hosts' => $hosts, 'mail' => $mail, 'environment' => $env];

        return [
            $p('saas', 'SaaS complet', 'Application, espace client, emails et protection.', ['dnssec' => true, 'turnstile' => true, 'search_console' => true, 'preview' => true] + $web, ['@', 'www', 'app'], true),
            $p('site', 'Site vitrine', 'Un site public, son www et son référencement.', ['turnstile' => true, 'search_console' => true, 'preview' => true] + $web, ['@', 'www']),
            $p('api', 'API', 'Point d’entrée sans challenge ni indexation.', $web, ['api']),
            $p('private', 'Application privée', 'Accès réservé, jamais proposée à Google.', $web, ['app']),
            $p('staging', 'Staging', 'Recette séparée de la production.', $web, ['staging'], false, 'staging'),
            $p('reserved', 'Domaine réservé', 'Le nom seul : aucun hébergement ni email.', $none, []),
            $p('custom', 'Personnalisée', 'Tu choisis chaque élément.', $none, ['@']),
        ];
    }
}
