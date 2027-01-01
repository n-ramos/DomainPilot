<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\OperationStep;

/** Change la délégation, uniquement sur un inventaire complet et sans DS résiduel. */
final class SwitchNameservers extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $zone = $this->zones->for($domain);
        $target = collect((array) data_get($domain->service('cloudflare')?->data, 'nameservers'))->map(fn ($n) => strtolower(rtrim($n, '.')))->sort()->values()->all();
        if ($target === []) {
            return Result::fail('Serveurs de noms Cloudflare inconnus. Relance la création de la zone.');
        }
        if ($zone->status === 'active') {
            return Result::done('La délégation est déjà active.');
        }
        if (! $zone->complete) {
            return Result::action('Inventaire DNS incomplet : la délégation est bloquée pour ne rien perdre. Importe la zone actuelle puis reprends.', ['needs_import' => true]);
        }
        $registrarId = data_get($step->input, 'connection_id');
        $manual = 'Chez ton registrar, vérifie qu’aucun DS (DNSSEC) n’est actif, puis remplace les serveurs de noms par : '.implode(', ', $target).'.';
        if (! $registrarId) {
            return data_get($step->input, 'confirmed') ? Result::done('Délégation déclarée effectuée.') : Result::action($manual, ['nameservers' => $target, 'confirmable' => true]);
        }
        $registrar = Connectors::registrar($this->connection($step, $domain));
        $current = collect((array) data_get($registrar->domain($domain->fqdn), 'nameservers', []))->map(fn ($n) => strtolower(rtrim($n, '.')))->sort()->values()->all();
        if ($current === $target) {
            return Result::done('Serveurs de noms déjà à jour.');
        }
        if ($ds = $registrar->dsRecords($domain->fqdn)) {
            $domain->update(['ds_records' => $ds]);

            return Result::action('Un DS est encore publié chez le registrar : changer les serveurs maintenant rendrait le domaine inaccessible. Désactive DNSSEC, attends l’expiration du TTL du DS, puis reprends.', ['ds' => count($ds)]);
        }
        $registrar->setNameservers($domain->fqdn, $target);
        $domain->update(['nameservers' => $target]);

        return Result::done('Serveurs de noms transmis au registrar.', ['previous' => $current]);
    }
}
