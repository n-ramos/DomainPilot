<?php

namespace App\Http\Middleware;

use Illuminate\Session\Middleware\StartSession as Base;

/**
 * Une page charge plusieurs images à la fois. Enregistrer la session à chacune écraserait ce qu'une requête
 * concurrente vient d'y écrire, comme la confirmation d'identité ou la page à rouvrir ensuite.
 */
class StartSession extends Base
{
    protected function saveSession($request)
    {
        if (! $request->routeIs('previews.image')) {
            parent::saveSession($request);
        }
    }
}
