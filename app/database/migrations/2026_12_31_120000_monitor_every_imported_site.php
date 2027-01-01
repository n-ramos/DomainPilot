<?php

use App\Models\Domain;
use App\Models\Host;
use Illuminate\Database\Migrations\Migration;

/** Tout site importé est surveillé. `next_check_at` déjà posé signale un site allumé puis éteint à la main. */
return new class extends Migration
{
    public function up(): void
    {
        $new = Host::query()->where('target', 'dokploy')->where('monitor_enabled', false)->whereNull('next_check_at')
            ->whereHas('domain', fn ($q) => $q->whereNull('archived_at')->whereDoesntHave('operations'));
        $ids = (clone $new)->distinct()->pluck('domain_id');
        // Trois minutes : le temps que les nouveaux conteneurs, qui savent lire un 404, soient en place.
        $new->update(['monitor_enabled' => true, 'next_check_at' => now()->addMinutes(3)]);
        Domain::query()->whereKey($ids)->get()->each(fn (Domain $d) => $d->update(['services' => ['monitoring' => true] + ($d->services ?? [])]));
    }
};
