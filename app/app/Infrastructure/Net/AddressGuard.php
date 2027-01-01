<?php

namespace App\Infrastructure\Net;

final class AddressGuard
{
    /** Plages non couvertes par FILTER_FLAG_NO_PRIV_RANGE | NO_RES_RANGE. */
    private const BLOCKED = [
        '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4',
        '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8', '::ffff:0:0/96', '::/96',
    ];

    public static function isPublic(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        $bin = (string) inet_pton($ip);
        foreach (self::BLOCKED as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $net = (string) inet_pton($net);
            if (strlen($net) !== strlen($bin)) {
                continue;
            }
            $bytes = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;
            if (substr($bin, 0, $bytes) === substr($net, 0, $bytes)
                && ($rest === 0 || (ord($bin[$bytes]) >> (8 - $rest)) === (ord($net[$bytes]) >> (8 - $rest)))) {
                return false;
            }
        }

        return true;
    }
}
