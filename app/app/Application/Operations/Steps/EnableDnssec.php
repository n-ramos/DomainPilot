<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\OperationStep;

final class EnableDnssec extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $zone = $this->zones->for($domain);
        if ($zone->connection?->provider !== 'cloudflare' || $zone->status !== 'active') {
            return Result::fail('DNSSEC s’active une fois la zone Cloudflare déléguée.');
        }
        $cf = Connectors::cloudflare($zone->connection);
        $state = $cf->dnssec($zone->remote_id);
        if (! in_array($state['status'] ?? '', ['active', 'pending'], true)) {
            $state = $cf->enableDnssec($zone->remote_id);
        }
        $key = ['algorithm' => $state['algorithm'] ?? null, 'public_key' => $state['public_key'] ?? null, 'flags' => $state['flags'] ?? 257];
        if (($state['status'] ?? '') === 'active') {
            $domain->setService('dnssec', 'active', null, ['ds' => $state['ds'] ?? null]);

            return Result::done('Chaîne de confiance validée.');
        }
        $domain->setService('dnssec', 'pending', 'DS à publier chez le registrar.', ['ds' => $state['ds'] ?? null]);
        if (empty($key['public_key'])) {
            return Result::wait('Cloudflare prépare la clé de signature.', $this->backoff($step));
        }
        if (! $step->submitted_at) {
            $registrar = $domain->registrar;
            if (! $registrar || ! $registrar->can('dnssec')) {
                if (! data_get($step->input, 'confirmed')) {
                    return Result::action('Ajoute ce DS chez ton registrar, puis confirme.', ['ds' => $state['ds'] ?? null, 'confirmable' => true]);
                }
            } else {
                $api = Connectors::registrar($registrar);
                $known = collect($api->dsRecords($domain->fqdn))->contains(fn ($d) => ($d['public_key'] ?? '') === $key['public_key']);
                if (! $known) {
                    try {
                        $api->addDs($domain->fqdn, $key);
                    } catch (ApiException $e) {
                        if ($e->kind !== 'unsupported') {
                            throw $e;
                        }

                        return Result::action('Ajoute ce DS chez ton registrar, puis confirme.', ['ds' => $state['ds'] ?? null, 'confirmable' => true]);
                    }
                }
            }
            $step->update(['submitted_at' => now()]);
        }

        return Result::wait('DS transmis, validation en attente chez Cloudflare.', $this->backoff($step, 120));
    }
}
