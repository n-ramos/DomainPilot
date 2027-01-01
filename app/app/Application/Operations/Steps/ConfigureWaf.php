<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\OperationStep;

/** Une règle ciblée, ajoutée à la suite des règles existantes. Aucun challenge : API, webhooks et sessions ne sont pas touchés. */
final class ConfigureWaf extends Step
{
    public const DESCRIPTION = 'DomainPilot · fichiers sensibles';

    public function run(OperationStep $step, Domain $domain): Result
    {
        $zone = $this->zones->for($domain);
        if ($zone->connection?->provider !== 'cloudflare') {
            return Result::fail('Le WAF requiert une zone Cloudflare.');
        }
        $cf = Connectors::cloudflare($zone->connection);
        try {
            $rules = $cf->firewallRules($zone->remote_id);
            $present = collect($rules)->contains(fn ($r) => ($r['description'] ?? '') === self::DESCRIPTION);
            if (! $present) {
                if (count($rules) >= 5) {
                    return Result::action('Les 5 règles personnalisées de l’offre gratuite sont déjà utilisées. Rien n’a été modifié.');
                }
                $cf->setFirewallRules($zone->remote_id, [...$rules, [
                    'action' => 'block', 'enabled' => true, 'description' => self::DESCRIPTION,
                    'expression' => '(http.request.uri.path contains "/.env") or (http.request.uri.path contains "/.git/") or (http.request.uri.path contains "/.aws/")',
                ]]);
            }
            $managed = $cf->managedRulesets($zone->remote_id);
        } catch (ApiException $e) {
            if ($e->transient()) {
                throw $e;
            }
            $domain->setService('waf', 'error', $e->getMessage());

            return Result::fail($e->getMessage());
        }
        $domain->setService('waf', 'active', null, ['managed' => $managed, 'rules' => count($rules) + ($present ? 0 : 1)]);

        $domain->refreshWaf();

        return Result::done($present ? 'Règle déjà en place.' : 'Règle ajoutée, règles existantes conservées.');
    }
}
