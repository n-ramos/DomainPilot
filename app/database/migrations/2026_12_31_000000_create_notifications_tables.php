<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', fn (Blueprint $t) => $t->text('push_keys')->nullable()); // chiffré

        Schema::create('notifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('domain_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('kind', 20);
            $t->string('title');
            $t->text('body');
            $t->string('url')->nullable(); // chemin interne
            $t->string('key');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'key']);
            $t->index(['user_id', 'created_at']);
        });

        Schema::create('push_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->char('endpoint_hash', 64)->unique();
            $t->text('subscription'); // chiffré
            $t->string('device', 80);
            $t->timestamp('last_sent_at')->nullable();
            $t->string('last_error')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('notifications');
        Schema::table('workspaces', fn (Blueprint $t) => $t->dropColumn('push_keys'));
    }
};
