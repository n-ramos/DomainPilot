<?php

namespace App\Application\Planning;

use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Registrar;
use App\Models\Quote;
use App\Models\Workspace;

/** Comparateur : disponibilité et prix demandés en direct, valables quelques minutes. */
final class Quotes
{
    /** @return list<array<string, mixed>> */
    public function compare(Workspace $ws, string $fqdn): array
    {
        $out = [];
        foreach ($ws->connections()->whereIn('provider', Connectors::with(Registrar::class))->where('status', 'connected')->orderBy('id')->get() as $c) {
            $row = ['registrar_id' => $c->id, 'registrar' => $c->name, 'provider' => $c->provider, 'can_purchase' => $c->can('purchase'), 'purchase_note' => data_get($c->capabilities, 'purchase.note')];
            if (! $c->can('availability')) {
                $out[] = $row + ['error' => 'Vérification indisponible avec cette connexion.'];

                continue;
            }
            try {
                $q = Connectors::registrar($c)->check($fqdn);
            } catch (ApiException $e) {
                $out[] = $row + ['error' => $e->getMessage()];

                continue;
            }
            $quote = Quote::create(['workspace_id' => $ws->id, 'connection_id' => $c->id, 'fqdn' => $fqdn, 'data' => $q, 'expires_at' => now()->addMinutes((int) config('domainpilot.quote_ttl_minutes'))]);
            $out[] = $row + $q + ['quote_id' => $quote->id, 'expires_at' => $quote->expires_at, 'cost_3' => self::cost($q, 3), 'cost_5' => self::cost($q, 5)];
        }
        Quote::where('expires_at', '<', now()->subDay())->delete();

        return $out;
    }

    /** Coût cumulé, options incluses. Null si le renouvellement est inconnu : aucune estimation inventée. @param array<string, mixed> $q */
    public static function cost(array $q, int $years): ?float
    {
        if (! isset($q['first_year'], $q['renewal'])) {
            return null;
        }

        return round($q['first_year'] + $q['renewal'] * ($years - 1) + ($q['privacy_price'] ?? 0) * $years, 2);
    }
}
