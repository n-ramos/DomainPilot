<?php

namespace App\Http\Support;

/** Vérification des signatures Svix (Resend) sur le corps brut. */
final class Svix
{
    public static function valid(string $secret, string $id, string $timestamp, string $signatures, string $body): bool
    {
        if ($id === '' || ! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
            return false;
        }
        $expected = self::sign($secret, $id, $timestamp, $body);
        foreach (explode(' ', $signatures) as $s) {
            if (str_starts_with($s, 'v1,') && hash_equals($expected, substr($s, 3))) {
                return true;
            }
        }

        return false;
    }

    public static function sign(string $secret, string $id, string $timestamp, string $body): string
    {
        return base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", (string) base64_decode((string) preg_replace('/^whsec_/', '', $secret)), true));
    }
}
