<?php

namespace App\Domain;

use InvalidArgumentException;

/** Nom de domaine normalisé : ASCII (IDNA) pour les échanges, Unicode pour l'affichage. */
final readonly class Fqdn
{
    private function __construct(public string $ascii, public string $unicode) {}

    public static function parse(string $value): self
    {
        $value = rtrim(mb_strtolower(trim($value)), '.');
        $ascii = $value === '' ? false : idn_to_ascii($value, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46);
        if ($ascii === false || strlen($ascii) > 253 || ! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])$/', $ascii)) {
            throw new InvalidArgumentException('Nom de domaine invalide.');
        }

        return new self($ascii, idn_to_utf8($ascii, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46) ?: $ascii);
    }

    /** Forme lisible d'un nom enregistré. */
    public static function show(string $ascii): string
    {
        return self::tryParse($ascii)->unicode ?? $ascii;
    }

    public static function tryParse(string $value): ?self
    {
        try {
            return self::parse($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
