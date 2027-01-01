<?php

namespace App\Application\Operations\Steps;

use App\Application\Discovery;
use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Domain\Dns\Record;
use App\Domain\Dns\ZoneDiff;
use App\Domain\Fr;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Net\DnsResolver;
use App\Models\Domain;
use App\Models\OperationStep;

/** Recopie la zone faisant autorité vers la nouvelle zone, puis vérifie la fidélité avant toute délégation. */
final class CopyZone extends Step
{
    /** @var list<string> */
    private array $unread = [];

    public function run(OperationStep $step, Domain $domain): Result
    {
        $zone = $this->zones->for($domain);
        if ($zone->complete && $zone->status === 'active') {
            return Result::done('La zone cible fait déjà autorité.');
        }
        $source = $this->source($step, $domain);
        if ($source === null) {
            return Result::action('La zone actuelle n’est pas lisible par API. Importe son export (BIND ou JSON) dans l’onglet Zone DNS, confirme que l’inventaire est complet, puis reprends.', ['needs_import' => true]);
        }
        $this->zones->snapshot($zone, 'Zone d’origine avant migration', $source);

        $current = $this->zones->current($zone);
        $present = array_map(fn (Record $r) => $r->key(), $current);
        $missing = array_values(array_filter($source, fn (Record $r) => ! in_array($r->key(), $present, true)));
        $changes = array_map(fn (Record $r) => ['op' => 'create', 'before' => null, 'after' => $r->with(['remote_id' => null, 'origin' => 'import', 'proxied' => false])->toArray()], $missing);
        // Cloudflare préremplit parfois une zone : ces entrées devinées ne remplacent jamais la source.
        if ($changes !== []) {
            $this->zones->apply($zone, $changes, ZoneDiff::hash(ZoneDiff::apply($current, $changes)), 'Copie de la zone d’origine');
        }
        $after = array_map(fn (Record $r) => $r->key(), $this->zones->current($zone));
        $lost = array_values(array_filter($source, fn (Record $r) => ! in_array($r->key(), $after, true)));
        if ($lost !== []) {
            return Result::action('Recopie à l’identique impossible pour '.Fr::count(count($lost), 'entrée').'. La délégation reste bloquée.', ['lost' => array_map(fn (Record $r) => $r->toArray(), $lost)]);
        }
        // Un ALIAS à la racine oublié couperait le site dès la délégation : il faut le recréer, ou y renoncer explicitement.
        $hash = hash('sha256', (string) json_encode($this->unread));
        if ($this->unread !== [] && data_get($step->input, 'approved_hash') !== $hash) {
            return Result::action('Non recopié, car DomainPilot ne sait pas le reproduire : '.implode(', ', $this->unread).'. Recrée l’équivalent dans Cloudflare avant de continuer. Approuve seulement une fois fait, ou si ces entrées ne servent plus. La délégation reste bloquée.', ['diff_hash' => $hash]);
        }
        $zone->update(['complete' => true]);

        return Result::done(count($source).' entrées vérifiées, '.count($missing).' recopiées.');
    }

    /** @return list<Record>|null */
    private function source(OperationStep $step, Domain $domain): ?array
    {
        $this->unread = [];
        $skip = fn (array $records) => array_values(array_filter($records, fn (Record $r) => ! ($r->type === 'NS' && $r->name === '@')));
        if (data_get($step->input, 'connection_id')) {
            $connection = $this->connection($step, $domain);
            // Une ancienne zone peut survivre chez le registrar alors que le DNS est ailleurs : seule celle qui répond est copiée.
            $ns = (array) data_get(Connectors::registrar($connection)->domain($domain->fqdn), 'nameservers', []) ?: app(DnsResolver::class)->nameservers($domain->fqdn);
            $provider = Connectors::dns($connection);
            if (Discovery::delegated($connection->provider, $ns) && $remote = $provider->findZone($domain->fqdn)) {
                $records = $skip($provider->records($remote['id'], $domain->fqdn));
                $this->unread = $provider->unread();

                return $records;
            }
        }
        $import = $domain->zone?->versions()->where('reason', 'Inventaire importé et confirmé')->latest('id')->first();

        return $import ? $skip(array_map(fn ($r) => Record::make($r), $import->records)) : null;
    }
}
