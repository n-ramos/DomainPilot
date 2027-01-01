<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Platform;
use App\Models\Domain;
use App\Models\Host;
use App\Models\OperationStep;

/** Crée la route sur la plateforme si besoin, puis enregistre l'association. Ne touche à aucune autre application. */
final class AttachHost extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $want = (array) data_get($step->input, 'host');
        $fqdn = $want['name'] === '@' ? $domain->fqdn : $want['name'].'.'.$domain->fqdn;
        $remoteId = null;
        $message = 'Route enregistrée.';
        $hosted = in_array($want['target'], Connectors::with(Platform::class), true);
        if ($hosted) {
            $connection = $this->connection($step, $domain);
            $api = Connectors::platform($connection);
            $label = Connectors::label($connection->provider);
            $payload = ['host' => $fqdn, 'path' => $want['path'], 'port' => (int) $want['port'], 'https' => $want['certificate'] !== 'none', 'certificateType' => $want['certificate']]
                + ($want['service_type'] === 'compose' ? ['serviceName' => $want['compose_service']] : []);
            $existing = collect($api->domains($want['service_type'], $want['service_id']))->first(fn ($d) => strtolower($d['host']) === $fqdn && ($d['path'] ?? '/') === $want['path']);
            $remoteId = $existing['domainId'] ?? null;
            $same = $existing && collect($payload)->every(fn ($v, $k) => ($existing[$k] ?? null) == $v);
            if (! $same) {
                // Une réponse perdue puis un port tu par l'API : cette trace reconnaît notre propre écriture.
                $sent = hash('sha256', (string) json_encode([$want['service_id'], $payload]));
                if ($existing) {
                    $hash = hash('sha256', (string) json_encode([$remoteId, self::settings($existing), $payload]));
                    if (! $this->ours($step, $existing, $payload, $sent) && $this->foreign($domain, $existing) && data_get($step->input, 'approved_hash') !== $hash) {
                        return Result::action("La route {$fqdn} a d’autres réglages dans {$label} : ".self::describe($existing).'. Approuve pour les remplacer par : '.self::describe($payload).'.', ['diff_hash' => $hash]);
                    }
                }
                $step->update(['output' => ['sent' => $sent] + ($step->output ?? [])]);
                $remoteId = $api->attach($want['service_type'], $want['service_id'], $payload, $existing);
            }
            $message = match (true) {
                $same => "Route déjà présente dans {$label}.",
                $api::DEPLOY_TO_APPLY => "Route enregistrée dans {$label}. Redéploie l’application pour l’activer.",
                $existing !== null => "Route {$label} mise à jour.",
                $want['service_type'] === 'compose' => 'Route créée. Un redéploiement du service Compose est nécessaire pour l’activer.',
                default => "Route créée dans {$label}.",
            };
        }
        $host = Host::firstOrNew(['domain_id' => $domain->id, 'name' => $want['name']]);
        $host->fill(array_intersect_key($want, array_flip(['environment', 'target', 'service_type', 'service_id', 'service_label', 'compose_service', 'port', 'path', 'certificate', 'address', 'redirect_to'])));
        $host->fill(['connection_id' => $hosted ? data_get($step->input, 'connection_id') : null, 'remote_id' => $remoteId])->save();

        return Result::done($message);
    }

    /** Cette étape a déjà envoyé ces réglages, et tout ce que l'API montre y correspond. @param array<string, mixed> $existing @param array<string, mixed> $payload */
    private function ours(OperationStep $step, array $existing, array $payload, string $sent): bool
    {
        return ($existing['port_hidden'] ?? false) && data_get($step->output, 'sent') === $sent && self::settings(['port' => $payload['port']] + $existing) === self::settings($payload);
    }

    /** Route jamais vue ici, ou modifiée sur la plateforme depuis la dernière lecture. @param array<string, mixed> $existing */
    private function foreign(Domain $domain, array $existing): bool
    {
        $known = $domain->hosts()->where('remote_id', $existing['domainId'])->first();

        return ! $known || ($existing['port_hidden'] ?? false) || self::settings($existing) !== self::settings(['port' => $known->port, 'https' => $known->certificate !== 'none', 'certificateType' => $known->certificate, 'serviceName' => $known->compose_service]);
    }

    /** @param array<string, mixed> $d @return array{int, bool, string, string} */
    private static function settings(array $d): array
    {
        return [(int) ($d['port'] ?? 0), (bool) ($d['https'] ?? false), $d['certificateType'] ?? 'none', (string) ($d['serviceName'] ?? '')];
    }

    /** @param array<string, mixed> $d */
    private static function describe(array $d): string
    {
        [$port, $https, $certificate, $service] = self::settings($d);

        return 'port '.(($d['port_hidden'] ?? false) ? 'non communiqué par l’API' : ($port ?: 'par défaut')).($https ? ', HTTPS' : ', sans HTTPS').', certificat '.($certificate === 'none' ? 'aucun' : $certificate).($service === '' ? '' : ", service {$service}");
    }
}
