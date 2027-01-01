<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Domain\Dns\Record;
use App\Domain\Dns\ZoneDiff;
use App\Domain\Fr;
use App\Models\Domain;
use App\Models\OperationStep;

/** Ajoute les entrées manquantes. Ce qui remplacerait une entrée existante attend une approbation liée au diff exact. */
class EnsureRecords extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $records = array_map(fn ($r) => Record::make($r, $domain->fqdn), (array) data_get($step->input, 'records', []));

        return $this->ensure($step, $domain, array_values($records));
    }

    /** @param list<Record> $wanted */
    protected function ensure(OperationStep $step, Domain $domain, array $wanted, bool $review = false): Result
    {
        $zone = $this->zones->for($domain);
        if (! $this->zones->isRemote($zone)) {
            return data_get($step->input, 'confirmed')
                ? Result::done('Entrées déclarées en place chez le DNS externe.')
                : Result::action('DNS externe : ajoute ces entrées chez ton fournisseur, puis confirme.', ['copy' => array_map(fn (Record $r) => $r->toArray(), $wanted), 'confirmable' => true]);
        }
        $current = $this->zones->current($zone);
        $origins = collect($this->zones->local($zone))->mapWithKeys(fn (Record $r) => [$r->key() => $r->origin]);
        $changes = [];
        $sensitive = $review;
        foreach ($wanted as $w) {
            if (array_filter($current, fn (Record $r) => $r->key() === $w->key())) {
                continue;
            }
            $address = ['A', 'AAAA', 'CNAME'];
            $clash = array_values(array_filter($current, fn (Record $r) => $r->name === $w->name && (
                $w->type === 'CNAME' || $r->type === 'CNAME'
                || (in_array($w->type, $address, true) && in_array($r->type, $address, true))
                || ($w->type === 'TXT' && $r->type === 'TXT' && preg_match('/^v=spf1/i', $w->content) && preg_match('/^v=spf1/i', $r->content))
            )));
            // Un site déjà protégé le reste quand sa cible change.
            if ($w->canBeProxied() && array_filter($clash, fn (Record $r) => $r->proxied)) {
                $w = $w->with(['proxied' => true]);
            }
            foreach ($clash as $i => $old) {
                // Lue chez le fournisseur ou saisie à la main : jamais remplacée sans accord, même par une route « Ailleurs » de même origine.
                $origin = $origins[$old->key()] ?? 'manual';
                $sensitive = $sensitive || in_array($origin, ['manual', 'import'], true) || $origin !== $w->origin;
                $changes[] = $i === 0 && $old->type === $w->type
                    ? ['op' => 'update', 'before' => $old->toArray(), 'after' => $w->with(['remote_id' => $old->remoteId])->toArray()]
                    : ['op' => 'delete', 'before' => $old->toArray(), 'after' => null];
            }
            if ($clash === [] || $clash[0]->type !== $w->type) {
                $changes[] = ['op' => 'create', 'before' => null, 'after' => $w->toArray()];
            }
        }
        if ($changes === []) {
            return Result::done('Entrées déjà en place.');
        }
        $changes = $this->zones->settle($zone, $current, $changes);
        $target = ZoneDiff::hash(ZoneDiff::apply($current, $changes));
        // L'accord porte sur ces modifications précises : une autre étape peut ajouter ses propres entrées entre-temps.
        $diffHash = hash('sha256', (string) json_encode($changes));
        if ($sensitive && data_get($step->input, 'approved_hash') !== $diffHash) {
            return Result::action($review ? 'Vérifie les entrées à publier avant de les approuver.' : 'Des entrées existantes seraient remplacées. Vérifie le diff avant d’approuver.', ['diff' => $changes, 'diff_hash' => $diffHash]);
        }
        $this->zones->apply($zone, $changes, $target, $step->label, $step->operation->user_id);

        return Result::done(Fr::count(count($changes), 'modification', 'appliquée').'.');
    }
}
