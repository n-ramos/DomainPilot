<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', fn (Blueprint $t) => $t->timestamp('mailed_at')->nullable());
        // Rien d'antérieur à la relance ne part par email.
        DB::table('notifications')->update(['mailed_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('notifications', fn (Blueprint $t) => $t->dropColumn('mailed_at'));
    }
};
