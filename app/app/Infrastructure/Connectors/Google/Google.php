<?php

namespace App\Infrastructure\Connectors\Google;

use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connector;
use Illuminate\Support\Facades\Http;

/** Site Verification v1 et Search Console v3 (webmasters), accès OAuth serveur. */
final class Google extends Connector
{
    protected const NAME = 'Google';

    public const BASE = 'https://www.googleapis.com';

    public const LABEL = 'Google Search Console';

    public const TEXT = 'Propriétés, vérification DNS, sitemaps et statistiques.';

    public const DOCS = 'https://developers.google.com/webmaster-tools/';

    public const ICON = 'search';

    public const MANY = false;

    public const SCOPES = ['openid', 'email', 'https://www.googleapis.com/auth/siteverification', 'https://www.googleapis.com/auth/webmasters'];

    public static function authorizeUrl(string $redirect, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query(['client_id' => config('domainpilot.google.client_id'), 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => implode(' ', self::SCOPES), 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state]);
    }

    /** @param array<string, string> $grant @return array<string, mixed> */
    public static function exchange(array $grant): array
    {
        $r = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', $grant + ['client_id' => config('domainpilot.google.client_id'), 'client_secret' => config('domainpilot.google.client_secret')]);
        if ($r->failed()) {
            throw new ApiException($r->serverError() ? 'server' : 'auth', $r->json('error') === 'invalid_grant' ? 'Google : autorisation révoquée ou expirée. Reconnecte le compte.' : 'Google : échange du jeton refusé.', status: $r->status());
        }

        return ['access_token' => $r->json('access_token'), 'expires_at' => time() + (int) $r->json('expires_in', 3600) - 60] + array_filter(['refresh_token' => $r->json('refresh_token'), 'id_token' => $r->json('id_token')]);
    }

    protected function token(): string
    {
        $c = $this->connection->credentials ?? [];
        if (($c['expires_at'] ?? 0) < time()) {
            // Google ne renvoie pas toujours un refresh token : l'ancien est conservé.
            $c = array_merge($c, array_diff_key(self::exchange(['grant_type' => 'refresh_token', 'refresh_token' => (string) ($c['refresh_token'] ?? '')]), ['id_token' => 1]));
            $this->connection->update(['credentials' => $c]);
        }

        return (string) $c['access_token'];
    }

    public function test(): array
    {
        $this->sites();

        return ['search_console' => self::yes(), 'site_verification' => self::probe(fn () => $this->call('GET', '/siteVerification/v1/webResource'), 'Autorisation Site Verification absente.')];
    }

    public function inventory(): array
    {
        return ['sites' => $this->sites()];
    }

    /** @return list<array{siteUrl: string, permissionLevel: string}> */
    public function sites(): array
    {
        return (array) $this->call('GET', '/webmasters/v3/sites')->json('siteEntry', []);
    }

    public function verificationToken(string $fqdn): string
    {
        return (string) $this->call('POST', '/siteVerification/v1/token', ['site' => ['type' => 'INET_DOMAIN', 'identifier' => $fqdn], 'verificationMethod' => 'DNS_TXT'])->json('token');
    }

    public function verify(string $fqdn): void
    {
        $this->call('POST', '/siteVerification/v1/webResource?verificationMethod=DNS_TXT', ['site' => ['type' => 'INET_DOMAIN', 'identifier' => $fqdn]]);
    }

    public function addSite(string $fqdn): void
    {
        $this->call('PUT', '/webmasters/v3/sites/'.rawurlencode('sc-domain:'.$fqdn));
    }

    public function submitSitemap(string $fqdn, string $sitemap): void
    {
        $this->call('PUT', '/webmasters/v3/sites/'.rawurlencode('sc-domain:'.$fqdn).'/sitemaps/'.rawurlencode($sitemap));
    }

    /** @param list<string> $dimensions @return list<array{keys?: list<string>, clicks: float, impressions: float, ctr: float, position: float}> */
    public function analytics(string $fqdn, string $from, string $to, array $dimensions = [], int $limit = 10): array
    {
        return (array) $this->call('POST', '/webmasters/v3/sites/'.rawurlencode('sc-domain:'.$fqdn).'/searchAnalytics/query', ['startDate' => $from, 'endDate' => $to, 'rowLimit' => $limit] + ($dimensions ? ['dimensions' => $dimensions] : []))->json('rows', []);
    }
}
