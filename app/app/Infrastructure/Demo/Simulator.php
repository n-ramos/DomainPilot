<?php

namespace App\Infrastructure\Demo;

use App\Domain\Dns\BindFile;
use App\Infrastructure\Connectors\Connectors;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

/**
 * Fournisseurs simulés pour la démo et les tests. Les vrais adaptateurs sont exercés :
 * seules les requêtes vers les hôtes en .test (domaine réservé) sont interceptées, avant tout accès réseau.
 * Chaque connecteur a son double à côté de lui (Gandi/GandiDemo.php).
 * Jamais chargé en production, voir DemoServiceProvider.
 */
final class Simulator
{
    private const KEY = 'domainpilot:demo';

    public const TOKEN = 'sim-token';

    /** @var array<string, mixed> */
    private array $s;

    public static function install(): void
    {
        Http::globalMiddleware(fn (callable $next) => function (RequestInterface $r, array $o) use ($next): PromiseInterface {
            if (! str_ends_with($r->getUri()->getHost(), '.test')) {
                return $next($r, $o);
            }
            // La vraie fabrique, sans envoi : une option que Guzzle refuserait en production échoue aussi ici.
            (new CurlFactory(0))->create($r, $o);
            $r->getBody()->rewind();

            return app(self::class)->handle($r, $o);
        });
    }

    /** @return array<string, mixed> */
    public static function state(): array
    {
        return Cache::get(self::KEY) ?? self::blank();
    }

    /** @param array<string, mixed> $state fusionné par clé pointée */
    public static function set(array $state): void
    {
        $s = self::state();
        foreach ($state as $path => $value) {
            // Séparateur « / » : les noms de domaine contiennent des points.
            $ref = &$s;
            foreach (explode('/', $path) as $key) {
                $ref = &$ref[$key];
            }
            $ref = $value;
            unset($ref);
        }
        Cache::forever(self::KEY, $s);
    }

    /** Fait échouer les prochaines requêtes correspondantes : code HTTP, « timeout » (non traitée) ou « lost » (traitée, réponse perdue). */
    public static function fail(string $pattern, int|string $how, int $times = 1): void
    {
        $s = self::state();
        $s['failures'][] = ['pattern' => $pattern, 'how' => $how, 'times' => $times];
        Cache::forever(self::KEY, $s);
    }

    /** @return list<string> requêtes reçues, « MÉTHODE hôte/chemin » */
    public static function log(string $pattern = '#.#'): array
    {
        return array_values(array_filter(self::state()['log'], fn ($l) => preg_match($pattern, $l) === 1));
    }

    /** @return class-string<DemoApi>|null */
    public static function double(string $provider): ?string
    {
        $class = (Connectors::MAP[$provider] ?? '').'Demo';

        return is_subclass_of($class, DemoApi::class) ? $class : null;
    }

    /** Connexion vers un double, prête à enregistrer. @return array{provider: string, base_url: string, credentials: array<string, mixed>} */
    public static function connection(string $provider, string $sim = ''): array
    {
        $class = Connectors::MAP[$provider];
        $secrets = array_keys(array_filter($class::FIELDS, fn (array $f) => $f['secret'] ?? false));

        return [
            'provider' => $provider,
            'base_url' => 'https://'.($sim ?: $provider).'.sim.test'.parse_url($class::BASE, PHP_URL_PATH),
            'credentials' => array_fill_keys([...$secrets, 'token', 'access_token'], self::TOKEN) + ['expires_at' => now()->addYears(5)->getTimestamp()],
        ];
    }

    /** @return array<string, mixed> */
    private static function blank(): array
    {
        return ['log' => [], 'failures' => [], 'seq' => 0, 'taken' => [], 'prices' => ['first' => 12.0, 'renewal' => 18.0], 'registrar' => [], 'orders' => [], 'zones' => [], 'livedns' => [], 'widgets' => [], 'dokploy' => [], 'coolify' => [], 'resend' => ['domains' => [], 'keys' => [], 'emails' => []], 'google' => ['sites' => [], 'verified' => []], 'sites' => [], 'hooks' => []];
    }

    /** @param array<string, mixed> $options */
    public function handle(RequestInterface $r, array $options): PromiseInterface
    {
        return Cache::lock(self::KEY.':lock', 10)->block(10, function () use ($r, $options): PromiseInterface {
            $this->s = self::state();
            $line = ($r->hasHeader('Dry-Run') ? 'DRY' : $r->getMethod()).' '.$r->getUri()->getHost().$r->getUri()->getPath();
            $this->s['log'] = array_slice([...$this->s['log'], $line], -500);
            $how = $this->failure($line);
            if ($how !== null && $how !== 'lost') {
                Cache::forever(self::KEY, $this->s);

                return $how === 'timeout' ? Create::rejectionFor(new ConnectException('cURL error 28: Operation timed out', $r)) : $this->respond($r, $options, [(int) $how, ['message' => 'Erreur simulée']]);
            }
            $result = $this->route($r);
            Cache::forever(self::KEY, $this->s);

            return $how === 'lost' ? Create::rejectionFor(new ConnectException('cURL error 28: Operation timed out', $r)) : $this->respond($r, $options, $result);
        });
    }

    private function failure(string $line): int|string|null
    {
        foreach ($this->s['failures'] as $i => $f) {
            if (preg_match($f['pattern'], $line)) {
                if (--$this->s['failures'][$i]['times'] <= 0) {
                    unset($this->s['failures'][$i]);
                }

                return $f['how'];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $options @param array{0: int, 1: mixed, 2?: array<string, string>} $result */
    private function respond(RequestInterface $r, array $options, array $result): PromiseInterface
    {
        [$status, $body] = $result;
        $html = is_string($body) && (isset($result[2]['Content-Type']) || ! str_ends_with($r->getUri()->getHost(), '.sim.test'));
        $response = new Response($status, ($result[2] ?? []) + ['Content-Type' => $html ? 'text/html' : 'application/json'], $html ? $body : (string) json_encode($body));
        if (is_callable($options['on_stats'] ?? null)) {
            $expiry = $this->s['sites'][$r->getUri()->getHost()]['certificate'] ?? null;
            $options['on_stats'](new TransferStats($r, $response, 0.05, null, $expiry ? ['certinfo' => [['Expire date' => $expiry]]] : []));
        }

        return Create::promiseFor($response);
    }

    /** @return array{0: int, 1: mixed, 2?: array<string, string>} */
    private function route(RequestInterface $r): array
    {
        $host = $r->getUri()->getHost();
        parse_str($r->getUri()->getQuery(), $q);
        $body = json_decode((string) $r->getBody(), true) ?: [];
        $m = $r->getMethod();
        $p = rawurldecode($r->getUri()->getPath());
        if (! str_ends_with($host, '.sim.test')) {
            return $this->site($host, $p, $body);
        }
        $name = (string) strstr($host, '.', true);
        if ($name === 'renderer') {
            return $this->renderer($p, $body);
        }
        // « dokploy2 » désigne un second serveur du même fournisseur ; « s3 » est un nom entier.
        $class = self::double($name) ?? self::double((string) preg_replace('/[-\d].*$/', '', $name));
        if ($class === null) {
            return [404, []];
        }
        $double = new $class($this->s);

        return $double->authorized($r) ? $double->handle($m, $p, $q, $body, $r) : [401, ['message' => 'Invalid token', 'name' => 'missing_api_key']];
    }

    /** @param array<string, mixed> $body @return array{0: int, 1: mixed, 2?: array<string, string>} */
    private function site(string $host, string $path, array $body): array
    {
        if (isset($this->s['hooks'][$host])) {
            $this->s['hooks'][$host][] = $body;

            return [200, ['ok' => true]];
        }
        $site = $this->s['sites'][$host] ?? ['status' => 200];

        return [$site['status'] ?? 200, $site['body'] ?? '<!doctype html><title>'.$host.'</title>', $site['headers'] ?? []];
    }

    // --- Zones Cloudflare ---------------------------------------------------------

    /** @return array<string, mixed> */
    public static function zone(string $id, string $name, string $status = 'pending'): array
    {
        return ['id' => $id, 'name' => $name, 'status' => $status, 'ns' => ['ada.ns.cloudflare.com', 'ben.ns.cloudflare.com'], 'records' => [], 'settings' => ['ssl' => 'full', 'always_use_https' => 'off', 'cache_level' => 'aggressive', 'browser_cache_ttl' => 14400], 'dnssec' => null, 'rules' => null];
    }

    /** Valeurs publiées dans l'une des zones simulées. @param array<string, mixed>|null $state état en cours de requête @return list<string> */
    public static function published(string $type, string $name, ?array $state = null): array
    {
        $out = [];
        foreach (($state ?? self::state())['zones'] as $z) {
            foreach ($z['records'] as $r) {
                if ($r['type'] === $type && $r['name'] === $name) {
                    $out[] = $type === 'TXT' ? BindFile::unquote($r['content']) : $r['content'];
                }
            }
        }

        return $out;
    }

    // --- Aperçus : images de démonstration préparées, aucun navigateur lancé ------------

    /** @param array<string, mixed> $b @return array{0: int, 1: mixed} */
    private function renderer(string $p, array $b): array
    {
        if ($p === '/compare') {
            return [200, ['percent' => $this->s['diff'] ?? ($b['before'] === $b['after'] ? 0 : 3.2), 'diff' => $b['after']]];
        }
        $host = (string) parse_url($b['url'], PHP_URL_HOST);
        $this->s['capture'] = $b;
        $n = ($this->s['shots'][$host.$b['format']] ?? -1) + 1;
        $this->s['shots'][$host.$b['format']] = $n;
        $dir = database_path('demo/previews');
        $file = "{$dir}/".strstr($host, '.', true)."-{$b['format']}-".($n % 2).'.webp';
        $file = is_file($file) ? $file : str_replace('-1.webp', '-0.webp', $file);
        $file = is_file($file) ? $file : "{$dir}/app-{$b['format']}-0.webp";
        if (! is_file($file)) {
            return [500, ['error' => 'Image de démonstration absente.']];
        }
        $image = base64_encode((string) file_get_contents($file));

        return [200, ['image' => $image, 'thumb' => is_file($t = str_replace('.webp', '-thumb.webp', $file)) ? base64_encode((string) file_get_contents($t)) : $image, 'ms' => 840]];
    }
}
