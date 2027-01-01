<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Totaux par jour : la disponibilité sur 30 jours se lit sans relire chaque contrôle. */
    public function up(): void
    {
        Schema::create('check_days', function (Blueprint $t) {
            $t->foreignId('host_id')->constrained()->cascadeOnDelete();
            $t->date('day')->index();
            $t->unsignedInteger('up');
            $t->unsignedInteger('total');
            $t->primary(['host_id', 'day']);
        });
        DB::statement("insert into check_days (host_id, day, up, total)
            select host_id, date(checked_at), count(*) filter (where status = 'up'), count(*) from checks
            where not maintenance and status in ('up', 'down') group by 1, 2");
    }

    public function down(): void
    {
        Schema::dropIfExists('check_days');
    }
};
