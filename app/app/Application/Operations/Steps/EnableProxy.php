<?php

namespace App\Application\Operations\Steps;

use App\Application\Dns\ZoneService;
use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Domain\Dns\Record;
use App\Domain\Dns\ZoneDiff;
use App\Domain\Fr;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Net\SafeHttp;
use App\Models\Domain;
use App\Models\OperationStep;

/** Fait passer les sites listés dans le plan par Cloudflare. Sans cela, le WAF ne voit aucun trafic. */
final class EnableProxy extends Step
{
    use ChecksOrigin;

    public function __construct(ZoneService $zones, private SafeHttp $http)
    {
        parent::__construct($zones);
    }

    public function run(OperationStep $step, Domain $domain): Result
    {
        $names = array_values((array) data_get($step->input, 'names', []));
        $zone = $this->zones->for($domain);
        if (! $zone->onCloudflare()) {
            return Result::fail('Le proxy requiert une zone Cloudflare.');
        }
        if ($refused = $this->refusedOrigin($domain, $names)) {
            return $step->attempts >= 10
                ? Result::action("Le serveur d’origine ne présente pas de certificat valide pour {$refused['host']} : {$refused['error']} Le proxy n’a pas été activé.")
                : Result::wait("Certificat d’origine en attente pour {$refused['host']}.", $this->backoff($step, 60));
        }
        // En mode Flexible, Cloudflare appelle le serveur en HTTP, qui renvoie vers HTTPS : le site tournerait en boucle.
        if (! in_array(Connectors::cloudflare($zone->getRelationValue('connection'))->setting((string) $zone->remote_id, 'ssl'), ['full', 'strict'], true)) {
            return Result::action('Le mode SSL de la zone couperait tes sites derrière le proxy. Active HTTPS strict, puis reprends. Rien n’a été modifié.');
        }
        $current = $this->zones->current($zone);
        $web = array_filter($current, fn (Record $r) => in_array($r->name, $names, true) && $r->canBeProxied());
        $missing = array_diff($names, array_map(fn (Record $r) => $r->name, $web));
        if ($missing !== []) {
            return Result::action('Aucune entrée DNS à faire passer par Cloudflare pour '.implode(', ', $missing).'. Ajoute-la dans la zone, puis reprends.');
        }
        $changes = array_map(fn (Record $r) => ['op' => 'update', 'before' => $r->toArray(), 'after' => $r->with(['proxied' => true, 'ttl' => 1])->toArray()], array_values(array_filter($web, fn (Record $r) => ! $r->proxied)));
        if ($changes === []) {
            $this->zones->sync($zone);

            return Result::done('Déjà derrière Cloudflare.');
        }
        $this->zones->apply($zone, $changes, ZoneDiff::hash(ZoneDiff::apply($current, $changes)), $step->label, $step->operation->user_id);

        return Result::done(Fr::count(count($changes), 'entrée').' derrière Cloudflare.');
    }
}
