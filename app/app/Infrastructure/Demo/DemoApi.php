<?php

namespace App\Infrastructure\Demo;

use Psr\Http\Message\RequestInterface;

/** Double d’un fournisseur : répond au format de sa vraie API, sans réseau. Trouvé par son nom, « {Connecteur}Demo ». */
abstract class DemoApi
{
    /** Commande payante telle qu'écrite dans Simulator::log(), pour un registrar. */
    public const ORDER = '';

    /** @param array<string, mixed> $s état partagé entre les doubles, modifié sur place */
    final public function __construct(protected array &$s) {}

    /** @param array<array-key, mixed> $q @param array<string, mixed> $b @return array{0: int, 1: mixed, 2?: array<string, string>} code, corps, en-têtes */
    abstract public function handle(string $m, string $p, array $q, array $b, RequestInterface $r): array;

    /** À remplacer quand l'API n'utilise ni « Bearer » ni « x-api-key ». */
    public function authorized(RequestInterface $r): bool
    {
        return in_array(Simulator::TOKEN, [substr($r->getHeaderLine('Authorization'), 7), $r->getHeaderLine('x-api-key')], true);
    }

    /** Clés à donner à Simulator::set() pour qu'une zone vide existe, pour un DnsProvider. @return array<string, mixed> */
    public static function emptyZone(string $fqdn): array
    {
        return [];
    }

    /** Serveur avec une application sans route, pour une Platform. @return array{state: array<string, mixed>, type: string, id: string} clés pour Simulator::set(), puis type et identifiant du service */
    public static function emptyService(): array
    {
        return ['state' => [], 'type' => '', 'id' => ''];
    }

    protected function id(string $prefix): string
    {
        return $prefix.str_pad((string) ++$this->s['seq'], 6, '0', STR_PAD_LEFT);
    }

    /** @param list<string> $ns */
    protected function register(string $fqdn, string $at, array $ns): void
    {
        $this->s['registrar'][$fqdn] = ['expires' => now()->addYear()->toIso8601String(), 'autorenew' => true, 'ns' => $ns, 'ds' => [], 'at' => $at];
    }
}
