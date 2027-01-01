<?php

namespace App\Application\Dns;

use RuntimeException;

final class ZoneDrift extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('La zone a changé chez le fournisseur depuis ta prévisualisation. Elle vient d’être relue : vérifie de nouveau les modifications.');
    }
}
