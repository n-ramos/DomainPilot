<?php

use App\Jobs\CheckDomain;
use App\Models\Domain;
use Illuminate\Database\Migrations\Migration;

/** Les premiers imports laissaient la surveillance éteinte. Un domaine configuré par l'assistant porte déjà un choix : il n'est pas touché. */
return new class extends Migration
{
    public function up(): void
    {
        Domain::query()->whereNull('archived_at')->whereDoesntHave('operations')->whereDoesntHave('hosts', fn ($q) => $q->whereNotNull('next_check_at'))->get()
            ->each(function (Domain $domain, int $i): void {
                // « monitoring: false » pouvait venir d'un simple réglage de capture.
                $domain->update(['services' => array_diff_key($domain->services ?? [], ['monitoring' => 1])]);
                rescue(fn () => CheckDomain::dispatch($domain->id)->delay(180 + $i * 5));
            });
    }
};
