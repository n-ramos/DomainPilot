<?php

namespace App\Domain;

final class Fr
{
    /** Accord en nombre par ajout de « s » : count(2, 'entrée', 'copiée') donne « 2 entrées copiées ». */
    public static function count(int $n, string ...$words): string
    {
        return $n.' '.implode(' ', array_map(fn ($w) => $n > 1 ? $w.'s' : $w, $words));
    }
}
