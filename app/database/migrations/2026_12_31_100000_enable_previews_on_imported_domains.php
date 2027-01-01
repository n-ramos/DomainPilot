<?php

use App\Jobs\CheckDomain;
use App\Models\Domain;
use Illuminate\Database\Migrations\Migration;

/** Les premiers imports ne demandaient aucune capture. Un domaine passé par l'assistant porte déjà un choix : il n'est pas touché. */
return new class extends Migration
{
    public function up(): void
    {
        Domain::query()->whereNull('services->preview')->with('hosts')->each(function (Domain $domain): void {
            $sites = $domain->hosts->where('target', 'dokploy')->whereNull('redirect_to');
            $sites = $sites->contains('name', '@') ? $sites->where('name', '!=', 'www') : $sites;
            if ($sites->isNotEmpty()) {
                $domain->hosts()->whereKey($sites->modelKeys())->update(['preview_enabled' => true, 'next_preview_at' => now()]);
                $domain->update(['services' => ['preview' => true] + ($domain->services ?? [])]);
            }
        });
        // Zones reliées à tort avant cette version : contrôle sans attendre le passage quotidien, une fois les nouveaux conteneurs en place.
        rescue(fn () => Domain::query()->whereNull('archived_at')->pluck('id')->each(fn ($id, $i) => CheckDomain::dispatch($id)->delay(180 + $i * 5)));
    }
};
