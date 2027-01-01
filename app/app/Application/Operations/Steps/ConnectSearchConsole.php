<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Domain\Dns\Record;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\OperationStep;

/** Jeton DNS, validation, ajout de la propriété puis sitemap facultatif. Les anciens jetons TXT sont conservés. */
final class ConnectSearchConsole extends EnsureRecords
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $google = Connectors::google($this->connection($step, $domain));
        if (! data_get($step->output, 'verified')) {
            $token = data_get($step->output, 'token') ?: $google->verificationToken($domain->fqdn);
            $step->update(['output' => ['token' => $token] + ($step->output ?? [])]);
            $published = $this->ensure($step, $domain, [Record::make(['type' => 'TXT', 'name' => '@', 'content' => $token, 'origin' => 'google'])]);
            if ($published->status !== 'succeeded') {
                return $published;
            }
            try {
                $google->verify($domain->fqdn);
            } catch (ApiException $e) {
                if ($e->kind !== 'invalid') {
                    throw $e;
                }
                $domain->setService('search_console', 'pending', 'Google ne voit pas encore le TXT.');

                return $step->started_at->lt(now()->subDays(3)) ? Result::action('Google ne valide pas la propriété après 72 heures. Vérifie le TXT.') : Result::wait('Google ne voit pas encore le TXT de vérification.', $this->backoff($step, 60));
            }
            $step->update(['output' => ['verified' => true] + ($step->output ?? [])]);
        }
        $google->addSite($domain->fqdn);
        $sitemap = data_get($step->input, 'sitemap');
        if ($sitemap) {
            $google->submitSitemap($domain->fqdn, $sitemap);
        }
        $domain->setService('search_console', 'active', null, ['sitemap' => $sitemap, 'connection_id' => data_get($step->input, 'connection_id')]);

        return Result::done($sitemap ? 'Propriété validée, sitemap soumis.' : 'Propriété validée.');
    }
}
