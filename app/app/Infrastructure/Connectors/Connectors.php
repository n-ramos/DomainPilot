<?php

namespace App\Infrastructure\Connectors;

use App\Infrastructure\Connectors\Cloudflare\Cloudflare;
use App\Infrastructure\Connectors\Coolify\Coolify;
use App\Infrastructure\Connectors\Dokploy\Dokploy;
use App\Infrastructure\Connectors\Gandi\Gandi;
use App\Infrastructure\Connectors\Google\Google;
use App\Infrastructure\Connectors\Hostinger\Hostinger;
use App\Infrastructure\Connectors\Infomaniak\Infomaniak;
use App\Infrastructure\Connectors\Resend\Resend;
use App\Infrastructure\Connectors\S3\S3;
use App\Infrastructure\Connectors\Scaleway\Scaleway;
use App\Models\Connection;

final class Connectors
{
    /**
     * Seul endroit où déclarer un fournisseur. La clé est enregistrée en base (connections.provider) : ne jamais la renommer.
     * L'ordre est celui de l'écran Connexions.
     *
     * @var array<string, class-string<Connector>>
     */
    public const MAP = [
        'dokploy' => Dokploy::class,
        'coolify' => Coolify::class,
        'cloudflare' => Cloudflare::class,
        'gandi' => Gandi::class,
        'infomaniak' => Infomaniak::class,
        'scaleway' => Scaleway::class,
        'hostinger' => Hostinger::class,
        's3' => S3::class,
        'resend' => Resend::class,
        'google' => Google::class,
    ];

    /** Fournisseurs qui remplissent au moins un de ces contrats (Registrar, DnsProvider, Platform). @param class-string ...$contracts @return list<string> */
    public static function with(string ...$contracts): array
    {
        return array_keys(array_filter(self::MAP, fn (string $class) => array_intersect($contracts, class_implements($class)) !== []));
    }

    /** Un fournisseur absent de cette version (retour arrière) ne casse pas la page. */
    public static function label(string $provider): string
    {
        return isset(self::MAP[$provider]) ? self::MAP[$provider]::LABEL : $provider;
    }

    public static function for(Connection $c): Connector
    {
        $class = self::MAP[$c->provider] ?? throw new ApiException('unsupported', "« {$c->provider} » n’est pas pris en charge par cette version de DomainPilot.");

        return new $class($c);
    }

    public static function dns(Connection $c): DnsProvider
    {
        $p = self::for($c);

        return $p instanceof DnsProvider ? $p : throw new ApiException('unsupported', self::label($c->provider).' ne gère pas les zones DNS.');
    }

    public static function registrar(Connection $c): Registrar
    {
        $p = self::for($c);

        return $p instanceof Registrar ? $p : throw new ApiException('unsupported', self::label($c->provider).' n’est pas un registrar pris en charge.');
    }

    public static function platform(Connection $c): Platform
    {
        $p = self::for($c);

        return $p instanceof Platform ? $p : throw new ApiException('unsupported', self::label($c->provider).' n’héberge pas d’applications.');
    }

    public static function cloudflare(Connection $c): Cloudflare
    {
        return new Cloudflare($c);
    }

    public static function s3(Connection $c): S3
    {
        return new S3($c);
    }

    public static function resend(Connection $c): Resend
    {
        return new Resend($c);
    }

    public static function google(Connection $c): Google
    {
        return new Google($c);
    }
}
