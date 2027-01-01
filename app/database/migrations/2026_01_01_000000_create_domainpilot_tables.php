<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspaces', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->json('settings')->nullable();
            $t->timestamps();
        });
        Schema::create('workspace_user', function (Blueprint $t) {
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('role', 20); // owner | member
            $t->primary(['workspace_id', 'user_id']);
        });
        Schema::table('users', fn (Blueprint $t) => $t->json('preferences')->nullable());

        Schema::create('projects', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('client')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'name']);
        });
        Schema::create('project_user', function (Blueprint $t) {
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('role', 20); // editor | viewer
            $t->primary(['project_id', 'user_id']);
        });

        Schema::create('connections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->string('provider', 30);
            $t->string('name');
            $t->string('base_url')->nullable();
            $t->text('credentials')->nullable(); // chiffré
            $t->string('status', 20)->default('unknown'); // connected | error | unknown | disconnected
            $t->json('capabilities')->nullable();
            $t->json('meta')->nullable();
            $t->json('inventory')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamp('last_synced_at')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'provider', 'name']);
        });

        Schema::create('domains', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $t->string('fqdn', 253);
            $t->string('unicode', 253);
            $t->string('state', 20)->default('active'); // pending | active | reserved | archived
            $t->string('environment', 20)->default('production');
            $t->string('profile', 40)->default('custom');
            $t->string('client')->nullable();
            $t->json('tags')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('registrar_id')->nullable()->constrained('connections')->nullOnDelete();
            $t->string('registrar_label')->nullable();
            $t->foreignId('dns_id')->nullable()->constrained('connections')->nullOnDelete();
            $t->json('nameservers')->nullable();
            $t->json('ds_records')->nullable();
            $t->boolean('privacy')->nullable();
            $t->boolean('auto_renew')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->decimal('purchase_price', 10, 2)->nullable();
            $t->decimal('renewal_price', 10, 2)->nullable();
            $t->string('currency', 3)->nullable();
            $t->json('services')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'fqdn']);
        });

        Schema::create('hosts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $t->string('name', 190)->default('@');
            $t->string('environment', 20)->default('production');
            $t->string('target', 20)->default('none'); // none | dokploy | external
            $t->foreignId('connection_id')->nullable()->constrained()->nullOnDelete();
            $t->string('service_type', 20)->nullable(); // application | compose
            $t->string('service_id')->nullable();
            $t->string('service_label')->nullable();
            $t->string('compose_service')->nullable();
            $t->unsignedInteger('port')->nullable();
            $t->string('path')->default('/');
            $t->string('certificate', 20)->default('letsencrypt');
            $t->string('address')->nullable(); // IP ou nom cible
            $t->string('remote_id')->nullable();
            $t->string('redirect_to')->nullable();
            $t->boolean('preview_enabled')->default(false);
            $t->boolean('monitor_enabled')->default(false);
            $t->unsignedInteger('monitor_interval')->default(5);
            $t->string('health_path')->nullable();
            $t->unsignedInteger('preview_interval')->default(24);
            $t->json('preview_masks')->nullable();
            $t->timestamp('next_check_at')->nullable()->index();
            $t->timestamp('next_preview_at')->nullable()->index();
            $t->timestamps();
            $t->unique(['domain_id', 'name']);
        });

        Schema::create('service_states', function (Blueprint $t) {
            $t->id();
            $t->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $t->string('service', 30);
            $t->string('state', 20)->default('unknown'); // pending | active | action_required | error | unknown | disabled
            $t->text('message')->nullable();
            $t->json('data')->nullable();
            $t->text('secret')->nullable(); // chiffré
            $t->timestamp('checked_at')->nullable();
            $t->timestamps();
            $t->unique(['domain_id', 'service']);
        });

        Schema::create('dns_zones', function (Blueprint $t) {
            $t->id();
            $t->foreignId('domain_id')->unique()->constrained()->cascadeOnDelete();
            $t->foreignId('connection_id')->nullable()->constrained()->nullOnDelete();
            $t->string('remote_id')->nullable();
            $t->string('status', 20)->default('local'); // local | pending | active
            $t->boolean('complete')->default(false); // inventaire issu de l'autorité ou d'un export
            $t->string('hash', 64)->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
        });
        Schema::create('dns_records', function (Blueprint $t) {
            $t->id();
            $t->foreignId('zone_id')->constrained('dns_zones')->cascadeOnDelete();
            $t->string('remote_id')->nullable();
            $t->string('type', 10);
            $t->string('name');
            $t->text('content');
            $t->unsignedInteger('ttl')->default(1);
            $t->unsignedInteger('priority')->nullable();
            $t->boolean('proxied')->default(false);
            $t->string('comment')->nullable();
            $t->string('origin', 20)->default('manual');
            $t->timestamps();
            $t->index(['zone_id', 'type', 'name']);
        });
        Schema::create('dns_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('zone_id')->constrained('dns_zones')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('reason');
            $t->json('records');
            $t->timestamps();
        });

        Schema::create('operations', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('domain_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('type', 40);
            $t->string('title');
            $t->string('status', 20)->default('draft'); // draft | queued | running | waiting | action_required | failed | succeeded | cancelled
            $t->json('plan');
            $t->string('plan_hash', 64);
            $t->decimal('price', 10, 2)->nullable();
            $t->string('currency', 3)->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
        Schema::create('operation_steps', function (Blueprint $t) {
            $t->id();
            $t->foreignUlid('operation_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('position');
            $t->string('key', 80);
            $t->string('handler', 40);
            $t->string('label');
            $t->text('detail')->nullable();
            $t->json('depends_on')->nullable();
            $t->json('input')->nullable();
            $t->json('output')->nullable();
            $t->string('status', 20)->default('pending');
            $t->text('message')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamp('submitted_at')->nullable(); // écriture non rejouable envoyée
            $t->timestamp('next_attempt_at')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->unique(['operation_id', 'key']);
        });

        Schema::create('quotes', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('connection_id')->constrained()->cascadeOnDelete();
            $t->string('fqdn', 253);
            $t->json('data');
            $t->timestamp('expires_at');
            $t->timestamps();
        });
        Schema::create('templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->json('config');
            $t->timestamps();
            $t->unique(['workspace_id', 'name']);
        });

        Schema::create('checks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('host_id')->constrained()->cascadeOnDelete();
            $t->string('source', 40)->default('local');
            $t->string('status', 10); // up | down | unknown
            $t->unsignedInteger('http_status')->nullable();
            $t->unsignedInteger('latency_ms')->nullable();
            $t->timestamp('certificate_expires_at')->nullable();
            $t->string('error')->nullable();
            $t->boolean('maintenance')->default(false);
            $t->timestamp('checked_at')->index();
            $t->index(['host_id', 'checked_at']);
        });
        Schema::create('incidents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $t->foreignId('host_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('kind', 40);
            $t->string('dedupe_key');
            $t->string('message');
            $t->timestamp('started_at');
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->index(['dedupe_key', 'resolved_at']);
        });
        Schema::create('maintenance_windows', function (Blueprint $t) {
            $t->id();
            $t->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $t->string('reason')->nullable();
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->timestamps();
        });
        Schema::create('probes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('token_hash', 64)->unique();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamps();
        });
        Schema::create('channels', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->string('type', 20); // mail | webhook
            $t->string('label');
            $t->text('config'); // chiffré
            $t->boolean('enabled')->default(true);
            $t->timestamp('last_sent_at')->nullable();
            $t->string('last_error')->nullable();
            $t->timestamps();
        });

        Schema::create('previews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('host_id')->constrained()->cascadeOnDelete();
            $t->string('path')->default('/');
            $t->string('format', 10); // desktop | mobile
            $t->string('status', 10); // success | failed
            $t->string('reason')->nullable();
            $t->string('file')->nullable();
            $t->string('thumb')->nullable();
            $t->string('hash', 64)->nullable();
            $t->unsignedInteger('bytes')->default(0);
            $t->unsignedInteger('render_ms')->nullable();
            $t->decimal('diff_percent', 6, 2)->nullable();
            $t->string('diff_file')->nullable();
            $t->boolean('reference')->default(false);
            $t->timestamp('captured_at');
            $t->index(['host_id', 'format', 'captured_at']);
        });

        Schema::create('mail_domains', function (Blueprint $t) {
            $t->id();
            $t->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $t->string('fqdn', 253);
            $t->string('remote_id')->nullable();
            $t->string('status', 30)->default('not_started');
            $t->json('records')->nullable();
            $t->string('from_address')->nullable();
            $t->string('from_name')->nullable();
            $t->string('key_id')->nullable();
            $t->text('key_secret')->nullable(); // chiffré
            $t->unsignedInteger('verify_attempts')->default(0);
            $t->timestamp('checked_at')->nullable();
            $t->timestamp('next_check_at')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamps();
            $t->unique(['domain_id', 'fqdn']);
        });
        Schema::create('mail_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('mail_domain_id')->nullable()->constrained()->nullOnDelete();
            $t->string('kind', 20); // test | notification
            $t->string('idempotency_key')->unique();
            $t->string('remote_id')->nullable()->index();
            $t->string('recipient');
            $t->string('status', 30)->default('pending');
            $t->string('error')->nullable();
            $t->timestamps();
        });
        Schema::create('webhook_events', function (Blueprint $t) {
            $t->id();
            $t->string('source', 20);
            $t->string('event_id');
            $t->string('type');
            $t->json('summary')->nullable();
            $t->timestamps();
            $t->unique(['source', 'event_id']);
        });

        Schema::create('search_stats', function (Blueprint $t) {
            $t->id();
            $t->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('days');
            $t->json('data');
            $t->timestamp('fetched_at');
            $t->unique(['domain_id', 'days']);
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $t->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action', 60);
            $t->string('summary');
            $t->string('level', 10)->default('info');
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'search_stats', 'webhook_events', 'mail_messages', 'mail_domains', 'previews', 'channels', 'probes', 'maintenance_windows', 'incidents', 'checks', 'templates', 'quotes', 'operation_steps', 'operations', 'dns_versions', 'dns_records', 'dns_zones', 'service_states', 'hosts', 'domains', 'connections', 'project_user', 'projects', 'workspace_user', 'workspaces'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('preferences'));
    }
};
