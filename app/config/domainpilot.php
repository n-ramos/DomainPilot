<?php

return [
    // Fournisseurs simulés. Refusé en production, quel que soit le réglage (voir DemoServiceProvider).
    'demo' => (bool) env('DOMAINPILOT_DEMO', false),

    // Les commandes payantes restent bloquées tant que ce réglage n'est pas activé explicitement.
    'purchases_enabled' => (bool) env('DOMAINPILOT_PURCHASES_ENABLED', false),
    'quote_ttl_minutes' => 15,

    // Réseaux depuis lesquels Traefik transmet l'adresse réelle du visiteur.
    'trusted_proxies' => explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16')),

    // Second facteur obligatoire. Ne peut pas être levé en production.
    'require_mfa' => env('APP_ENV') === 'production' || (bool) env('DOMAINPILOT_REQUIRE_MFA', true),

    // Jeton GitHub en lecture seule sur le dépôt, pour connaître la version publiée. Inutile si le dépôt est public.
    'repository' => env('DOMAINPILOT_REPOSITORY', 'n-ramos/DomainPilot'),
    'update_token' => env('DOMAINPILOT_UPDATE_TOKEN'),

    'timezone' => env('DOMAINPILOT_TIMEZONE', 'Europe/Paris'),

    'renderer' => [
        'url' => env('RENDERER_URL', 'http://127.0.0.1:3300'),
        'token' => env('RENDERER_TOKEN'),
    ],

    'previews' => [
        'keep' => 5,
        'diff_threshold' => (float) env('PREVIEW_DIFF_THRESHOLD', 10),
        'max_bytes_per_project' => (int) env('PREVIEW_MAX_MB_PER_PROJECT', 200) * 1024 * 1024,
    ],

    'monitoring' => [
        'retention_days' => (int) env('CHECK_RETENTION_DAYS', 90),
        'domain_expiry_days' => 30,
        'certificate_expiry_days' => 14,
        'failures_before_incident' => 2,
    ],

    'resend' => [
        'admin_key' => env('RESEND_ADMIN_API_KEY'),
        'webhook_secret' => env('RESEND_WEBHOOK_SECRET'),
        // Facultatif : vide, la limite suit l'offre détectée chez Resend.
        'limits' => [
            'domains' => ((int) env('RESEND_LIMIT_DOMAINS')) ?: null,
            'daily' => ((int) env('RESEND_LIMIT_DAILY')) ?: null,
            'monthly' => ((int) env('RESEND_LIMIT_MONTHLY')) ?: null,
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    ],
];
