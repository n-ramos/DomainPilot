<?php

namespace App\Infrastructure\Net;

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Requêtes vers des destinations publiques uniquement : chaque saut est résolu, contrôlé,
 * puis la connexion est épinglée sur l'adresse vérifiée (pas de rebinding DNS).
 */
class SafeHttp
{
    private const MAX_BYTES = 5_000_000;

    public function __construct(private DnsResolver $dns) {}

    /** @return array{response: Response, ms: int, certificate_expires_at: ?int, url: string} */
    public function get(string $url, int $timeout = 10, int $redirects = 5): array
    {
        // Une page de connexion peut boucler sans les cookies posés par ses propres redirections.
        $cookies = new CookieJar;
        for ($hop = 0; ; $hop++) {
            $result = $this->send('GET', $url, null, $timeout, cookies: $cookies);
            $location = $result['response']->header('Location');
            if ($location === '' || ! in_array($result['response']->status(), [301, 302, 303, 307, 308], true)) {
                return $result + ['url' => $url];
            }
            if ($hop >= $redirects) {
                throw new BlockedDestination('Trop de redirections.');
            }
            $url = $this->absolute($url, $location);
        }
    }

    /** @param array<string, mixed> $json @param array<string, string> $headers */
    public function post(string $url, array $json, array $headers = [], int $timeout = 10): Response
    {
        return $this->send('POST', $url, $json, $timeout, $headers)['response'];
    }

    /** Vérifie le certificat présenté par le serveur d'origine lui-même, sans passer par un proxy. Null si valide. */
    public function originCertificateError(string $host, string $ip): ?string
    {
        if (! AddressGuard::isPublic($ip)) {
            return 'adresse d’origine non publique.';
        }
        try {
            Http::timeout(10)->connectTimeout(5)->withOptions(['allow_redirects' => false, 'proxy' => '', 'curl' => [CURLOPT_RESOLVE => ["{$host}:443:".(str_contains($ip, ':') ? "[{$ip}]" : $ip)]]])->head("https://{$host}/");

            return null;
        } catch (ConnectionException $e) {
            return str_contains($e->getMessage(), 'SSL') ? 'certificat refusé.' : 'connexion HTTPS impossible.';
        }
    }

    /** @return array{host: string, port: int, ips: list<string>} */
    public function inspect(string $url): array
    {
        $p = parse_url($url);
        $scheme = strtolower($p['scheme'] ?? '');
        $host = strtolower(trim($p['host'] ?? '', '[]'));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($p['user']) || isset($p['pass']) || preg_match('/[\x00-\x1f\x7f]/', $url)
            // Un nom que curl lirait autrement échapperait à l'adresse épinglée. Un domaine accentué s'écrit en xn--.
            || (! preg_match('/\A[a-z0-9._-]+\z/', $host) && ! filter_var($host, FILTER_VALIDATE_IP))) {
            throw new BlockedDestination('Adresse non autorisée.');
        }
        $port = $p['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (! in_array($port, [80, 443], true)) {
            throw new BlockedDestination("Port {$port} non autorisé.");
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->dns->addresses($host);
        if ($ips === []) {
            throw new UnresolvedHost("« {$host} » ne se résout pas.");
        }
        foreach ($ips as $ip) {
            if (! AddressGuard::isPublic($ip)) {
                throw new BlockedDestination("« {$host} » pointe vers une adresse non publique.");
            }
        }

        return ['host' => $host, 'port' => $port, 'ips' => $ips];
    }

    /** @param array<string, mixed>|null $json @param array<string, string> $headers @return array{response: Response, ms: int, certificate_expires_at: ?int} */
    private function send(string $method, string $url, ?array $json, int $timeout, array $headers = [], ?CookieJar $cookies = null): array
    {
        ['host' => $host, 'port' => $port, 'ips' => $ips] = $this->inspect($url);
        $pinned = implode(',', array_map(fn ($ip) => str_contains($ip, ':') ? "[{$ip}]" : $ip, $ips));
        $start = hrtime(true);
        $response = Http::withHeaders(['Accept-Encoding' => 'identity'] + $headers)
            ->withUserAgent('DomainPilot/1.0 (surveillance)')
            ->timeout($timeout)->connectTimeout(5)
            ->withOptions(['allow_redirects' => false, 'proxy' => '', 'cookies' => $cookies ?? false, 'protocols' => ['http', 'https'],
                // La limite porte sur les octets reçus : décompresser laisserait passer une réponse mille fois plus grosse.
                'decode_content' => false,
                // Guzzle refuse les options curl hors de sa liste : la taille se limite pendant la réception.
                'progress' => fn (int|float $total, int|float $read) => $read > self::MAX_BYTES,
                'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinned}"], CURLOPT_CERTINFO => true]])
            ->send($method, $url, $json === null ? [] : ['json' => $json]);
        $expiry = $response->handlerStats()['certinfo'][0]['Expire date'] ?? null;

        return ['response' => $response, 'ms' => (int) ((hrtime(true) - $start) / 1e6), 'certificate_expires_at' => $expiry ? (strtotime($expiry) ?: null) : null];
    }

    private function absolute(string $base, string $location): string
    {
        return (string) UriResolver::resolve(new Uri($base), new Uri($location));
    }
}
