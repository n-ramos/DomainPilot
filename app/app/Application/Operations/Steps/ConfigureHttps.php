<?php

namespace App\Application\Operations\Steps;

use App\Application\Dns\ZoneService;
use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Net\SafeHttp;
use App\Models\Domain;
use App\Models\OperationStep;

/** Full (strict) seulement après contrôle du certificat présenté par chaque origine. HSTS n'est jamais activé ici. */
final class ConfigureHttps extends Step
{
    use ChecksOrigin;

    public function __construct(ZoneService $zones, private SafeHttp $http)
    {
        parent::__construct($zones);
    }

    public function run(OperationStep $step, Domain $domain): Result
    {
        $zone = $this->zones->for($domain);
        if ($zone->connection?->provider !== 'cloudflare') {
            return Result::fail('HTTPS strict requiert une zone Cloudflare.');
        }
        if ($refused = $this->refusedOrigin($domain)) {
            $domain->setService('https_strict', 'pending', "Certificat d’origine non valide pour {$refused['host']}.");

            return $step->attempts >= 10
                ? Result::action("Le serveur d’origine ne présente pas de certificat valide pour {$refused['host']} : {$refused['error']} Le mode SSL n’a pas été modifié.")
                : Result::wait("Certificat d’origine en attente pour {$refused['host']}.", $this->backoff($step, 60));
        }
        $cf = Connectors::cloudflare($zone->connection);
        $before = ['ssl' => $cf->setting($zone->remote_id, 'ssl'), 'always_use_https' => $cf->setting($zone->remote_id, 'always_use_https')];
        foreach (['ssl' => 'strict', 'always_use_https' => 'on'] as $key => $value) {
            if ($before[$key] !== $value) {
                $cf->setSetting($zone->remote_id, $key, $value);
            }
        }
        $domain->setService('https_strict', 'active', null, ['before' => $before]);

        return Result::done('Mode Full (strict) et redirection HTTPS actifs.', ['before' => $before]);
    }
}
