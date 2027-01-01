<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\OperationStep;

/**
 * Seule étape payante. `submitted_at` est enregistré AVANT l'envoi : une fois posé, la commande
 * n'est plus jamais envoyée, seul son statut est relu.
 */
final class PurchaseDomain extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $registrar = Connectors::registrar($this->connection($step, $domain));

        if ($step->submitted_at !== null) {
            return $this->reconcile($step, $domain, $registrar->orderStatus($domain->fqdn));
        }
        $known = $registrar->orderStatus($domain->fqdn);
        if ($known === 'registered') {
            return $this->registered($domain, 'Déjà présent sur le compte : aucune commande envoyée.');
        }
        if ($known === 'pending') {
            $step->update(['submitted_at' => now()]); // commande déjà en cours sur ce compte : suivie, jamais doublée

            return $this->reconcile($step, $domain, $known);
        }
        if (! config('domainpilot.purchases_enabled')) {
            return Result::action('Les achats sont désactivés sur ce serveur (DOMAINPILOT_PURCHASES_ENABLED). Achète le domaine chez le registrar puis reprends, ou active les commandes.');
        }
        $approved = (array) data_get($step->input, 'quote');
        $fresh = $registrar->check($domain->fqdn);
        if ($fresh['available'] !== true) {
            return Result::fail($fresh['available'] === false ? 'Le domaine n’est plus disponible.' : 'Disponibilité non confirmée par le registrar. Aucun achat envoyé.');
        }
        if ($fresh['first_year'] === null) {
            return Result::fail('Prix non communiqué par le registrar. Aucun achat envoyé.');
        }
        // L'accord vaut pour un prix, un renouvellement et une durée limitée ; au-delà, il faut un nouvel accord sur le devis du moment.
        $hash = hash('sha256', (string) json_encode([$domain->fqdn, ...self::terms($fresh)]));
        $renewed = data_get($step->input, 'approved_hash');
        $changed = $renewed ? $renewed !== $hash : self::terms($approved) !== self::terms($fresh);
        $at = data_get($step->input, 'approved_at') ?? $step->operation->approved_at;
        if ($changed || now()->subMinutes((int) config('domainpilot.quote_ttl_minutes'))->gt($at)) {
            return Result::action(($changed ? 'Le prix a changé.' : 'Le devis a expiré.').' Aucun achat envoyé. Nouveau devis : '.self::describe($fresh).'. Approuve pour commander à ces conditions.', ['diff_hash' => $hash]);
        }
        $approved = $fresh;
        $step->operation->update(['price' => $fresh['first_year'], 'currency' => $fresh['currency']]);
        $domain->update(['purchase_price' => $fresh['first_year'], 'renewal_price' => $fresh['renewal'], 'currency' => $fresh['currency']]);
        $step->update(['submitted_at' => now()]);
        try {
            $registrar->order($domain->fqdn, $approved, (bool) $domain->privacy);
        } catch (ApiException $e) {
            if (! $e->sent) {
                $step->update(['submitted_at' => null]); // la vraie commande n'est pas partie : l'étape peut être rejouée
                throw $e;
            }
            if (in_array($e->kind, ['timeout', 'server'], true)) {
                return Result::wait('Réponse du registrar perdue. La commande n’est pas renvoyée, son statut est recherché.', 60);
            }
            $step->update(['submitted_at' => null]); // refus explicite : rien n'a été commandé

            return Result::fail($e->getMessage());
        }

        return $this->reconcile($step, $domain, $registrar->orderStatus($domain->fqdn));
    }

    private function reconcile(OperationStep $step, Domain $domain, string $status): Result
    {
        return match ($status) {
            'registered' => $this->registered($domain, 'Domaine enregistré.'),
            'pending' => Result::wait('Commande acceptée, enregistrement en cours chez le registrar.', $this->backoff($step, 30)),
            'failed' => Result::fail('Le registrar signale un échec de la commande. Vérifie-la dans ton compte avant toute nouvelle demande.'),
            default => $step->submitted_at->gt(now()->subHour())
                ? Result::wait('Commande envoyée, pas encore visible chez le registrar.', $this->backoff($step, 60))
                : Result::action('Commande envoyée mais introuvable chez le registrar. Vérifie ton compte et tes factures : DomainPilot ne la renverra pas.'),
        };
    }

    private function registered(Domain $domain, string $message): Result
    {
        $info = Connectors::registrar($domain->registrar()->firstOrFail())->domain($domain->fqdn) ?? [];
        $domain->update(array_filter(['expires_at' => $info['expires_at'] ?? null, 'auto_renew' => $info['auto_renew'] ?? null, 'nameservers' => $info['nameservers'] ?? null], fn ($v) => $v !== null));

        return Result::done($message);
    }

    /** Conditions sur lesquelles porte l'accord. Un renouvellement inconnu reste null. @param array<string, mixed> $q @return list<string|null> */
    private static function terms(array $q): array
    {
        $amount = fn (string $k) => isset($q[$k]) ? number_format((float) $q[$k], 2, '.', '') : null;

        return [$q['currency'] ?? null, $amount('first_year'), $amount('renewal'), $amount('privacy_price')];
    }

    /** @param array<string, mixed> $q */
    private static function describe(array $q): string
    {
        $money = fn (float $v) => number_format($v, 2, ',', ' ').' '.$q['currency'].' '.($q['taxes_included'] ? 'TTC' : 'HT');

        return $money((float) $q['first_year']).' la première année, '.($q['renewal'] === null ? 'renouvellement non communiqué' : 'puis '.$money((float) $q['renewal']).' par an');
    }
}
