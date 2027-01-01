<?php

namespace App\Infrastructure\Connectors\S3;

use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use SensitiveParameter;

/**
 * Signature AWS V4 pour S3, vérifiée par les exemples publiés par AWS.
 * https://docs.aws.amazon.com/AmazonS3/latest/developerguide/sig-v4-header-based-auth.html
 * https://docs.aws.amazon.com/AmazonS3/latest/developerguide/sigv4-query-string-auth.html — relevés le 01/01/2027.
 */
final readonly class Signature
{
    public function __construct(private string $id, #[SensitiveParameter] private string $secret, private string $region) {}

    /** Signe la requête telle qu'elle part : chemin et paramètres doivent déjà être encodés (RFC 3986). */
    public function sign(RequestInterface $r): RequestInterface
    {
        $time = now()->utc()->format('Ymd\THis\Z');
        $body = (string) $r->getBody();
        $hash = hash('sha256', $body);
        $r = ($body === '' ? $r->withoutHeader('Content-Type') : $r)->withHeader('x-amz-content-sha256', $hash)->withHeader('x-amz-date', $time);
        $headers = [];
        foreach (['content-type', 'host', 'x-amz-content-sha256', 'x-amz-date'] as $name) {
            if ($r->hasHeader($name)) {
                $headers[$name] = trim($r->getHeaderLine($name));
            }
        }
        $signature = $this->compute($r->getMethod(), $r->getUri(), $headers, $hash, $time);

        return $r->withHeader('Authorization', "AWS4-HMAC-SHA256 Credential={$this->id}/{$this->scope($time)},SignedHeaders=".implode(';', array_keys($headers)).",Signature={$signature}");
    }

    /** Adresse de lecture temporaire. Elle vaut un accès : ni journal, ni page. */
    public function presign(string $url, int $seconds): string
    {
        $time = now()->utc()->format('Ymd\THis\Z');
        $uri = new Uri($url);
        $query = http_build_query(['X-Amz-Algorithm' => 'AWS4-HMAC-SHA256', 'X-Amz-Credential' => "{$this->id}/{$this->scope($time)}", 'X-Amz-Date' => $time, 'X-Amz-Expires' => $seconds, 'X-Amz-SignedHeaders' => 'host'], '', '&', PHP_QUERY_RFC3986);
        $uri = $uri->withQuery(ltrim($uri->getQuery().'&'.$query, '&'));
        $host = $uri->getHost().($uri->getPort() ? ':'.$uri->getPort() : '');

        return $uri.'&X-Amz-Signature='.$this->compute('GET', $uri, ['host' => $host], 'UNSIGNED-PAYLOAD', $time);
    }

    private function scope(string $time): string
    {
        return substr($time, 0, 8)."/{$this->region}/s3/aws4_request";
    }

    /** @param array<string, string> $headers en minuscules, triés */
    private function compute(string $method, UriInterface $uri, array $headers, string $hash, string $time): string
    {
        $query = array_map(fn (string $p) => str_contains($p, '=') ? $p : $p.'=', array_filter(explode('&', $uri->getQuery())));
        sort($query, SORT_STRING);
        $lines = implode('', array_map(fn (string $k, string $v) => "{$k}:{$v}\n", array_keys($headers), $headers));
        $canonical = implode("\n", [$method, $uri->getPath() ?: '/', implode('&', $query), $lines, implode(';', array_keys($headers)), $hash]);
        $key = 'AWS4'.$this->secret;
        foreach (explode('/', $this->scope($time)) as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }

        return hash_hmac('sha256', "AWS4-HMAC-SHA256\n{$time}\n{$this->scope($time)}\n".hash('sha256', $canonical), $key);
    }
}
