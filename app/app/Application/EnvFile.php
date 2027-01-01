<?php

namespace App\Application;

use App\Models\Domain;

/** Modification ciblée d'un bloc d'environnement, sans toucher aux autres lignes. */
final class EnvFile
{
    /** Variables que DomainPilot sait proposer. @return array<string, string|null> */
    public static function proposals(Domain $domain): array
    {
        $mail = $domain->mailDomains->first(fn ($m) => $m->status === 'verified' && $m->key_secret);
        $turnstile = $domain->service('turnstile');

        return array_filter([
            'APP_URL' => 'https://'.$domain->fqdn,
            'MAIL_MAILER' => $mail ? 'resend' : null,
            'RESEND_API_KEY' => $mail?->key_secret,
            'MAIL_FROM_ADDRESS' => $mail?->from_address,
            'MAIL_FROM_NAME' => $mail?->from_name ? '"'.addcslashes($mail->from_name, '"\\$').'"' : null,
            'TURNSTILE_SITE_KEY' => data_get($turnstile?->data, 'sitekey'),
            'TURNSTILE_SECRET_KEY' => $turnstile?->secret,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** @param list<string> $keys @param bool $raw sans les guillemets d'un fichier .env @return array<string, string> */
    public static function resolve(Domain $domain, array $keys, bool $raw = false): array
    {
        $values = array_intersect_key(self::proposals($domain), array_flip($keys));

        return $raw ? array_map(fn (string $v) => preg_match('/^"(.*)"$/', $v, $m) ? stripslashes($m[1]) : $v, $values) : $values;
    }

    /** @param array<string, string> $values */
    public static function set(string $env, array $values): string
    {
        foreach ($values as $key => $value) {
            $line = $key.'='.str_replace(["\r", "\n"], '', $value);
            $pattern = '/^'.preg_quote($key, '/').'=.*$/m';
            $env = preg_match($pattern, $env)
                ? (string) preg_replace_callback($pattern, fn () => $line, $env)
                : rtrim($env, "\n").($env === '' ? '' : "\n").$line;
        }

        return $env;
    }

    public static function get(string $env, string $key): ?string
    {
        return preg_match('/^'.preg_quote($key, '/').'=(.*)$/m', $env, $m) ? $m[1] : null;
    }

    /** @param list<string> $keys */
    public static function fingerprint(string $env, array $keys): string
    {
        sort($keys);

        return hash_hmac('sha256', implode("\n", array_map(fn ($k) => $k.'='.(self::get($env, $k) ?? "\0"), $keys)), (string) config('app.key'));
    }

    public static function isSecret(string $key): bool
    {
        return (bool) preg_match('/(SECRET|_API_KEY|PASSWORD|TOKEN)/', $key);
    }
}
