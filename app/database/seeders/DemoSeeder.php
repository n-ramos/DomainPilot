<?php

namespace Database\Seeders;

use App\Application\Monitoring\Checker;
use App\Application\Operations\Operations;
use App\Application\Operations\Runner;
use App\Application\Planning\Planner;
use App\Application\Planning\Profiles;
use App\Infrastructure\Demo\Simulator;
use App\Jobs\CapturePreview;
use App\Jobs\CheckDomain;
use App\Jobs\FetchSearchStats;
use App\Jobs\SyncConnection;
use App\Models\Check;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\Host;
use App\Models\Incident;
use App\Models\MailMessage;
use App\Models\Operation;
use App\Models\Template;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Espace de démonstration sur le domaine réservé .test : noms, clients et chiffres fictifs.
 * Les domaines passent par le vrai planificateur et le vrai moteur, face aux fournisseurs simulés.
 */
class DemoSeeder extends Seeder
{
    public const EMAIL = 'demo@domainpilot.test';

    public const PASSWORD = 'demo-domainpilot';

    private Workspace $ws;

    private User $user;

    /** @var array<string, Connection> */
    private array $c = [];

    public function run(): void
    {
        if (! config('domainpilot.demo') || ! app()->environment('local', 'testing')) {
            throw new RuntimeException('Démo refusée : DOMAINPILOT_DEMO=true et APP_ENV=local sont requis.');
        }
        if (User::exists()) {
            throw new RuntimeException('Base non vide. Lance « php artisan migrate:fresh --seed » sur une base de démo.');
        }
        config(['queue.default' => 'sync']);
        Cache::forget('domainpilot:demo');
        Storage::deleteDirectory('previews');
        $end = Carbon::now();
        try {
            Carbon::setTestNow($end->copy()->subDays(45));
            $this->providers();
            $this->domains();
            Carbon::setTestNow($end);
            $this->history();
        } finally {
            Carbon::setTestNow();
        }
        $this->command->info('Démo prête : '.self::EMAIL.' / '.self::PASSWORD);
    }

    private function providers(): void
    {
        $this->user = User::create(['name' => 'Camille Demo', 'email' => self::EMAIL, 'password' => Hash::make(self::PASSWORD)]);
        $this->ws = Workspace::create(['name' => 'Espace de démonstration']);
        $this->ws->users()->attach($this->user, ['role' => 'owner']);
        $app = fn (string $name, string $project, string $env = 'production') => ['type' => 'application', 'name' => $name, 'project' => $project, 'environment' => $env, 'status' => 'done', 'env' => "APP_NAME={$name}\nAPP_ENV={$env}"];
        $deploy = fn (string $id) => [['deploymentId' => "d-{$id}", 'title' => 'Mise à jour', 'status' => 'done', 'createdAt' => now()->addDays(40)->toIso8601String()]];
        // Déjà en ligne sur le serveur, jamais ajoutés ici : la fiche les propose.
        $online = fn (string $id, string $host) => [$id => ['domainId' => $id, 'applicationId' => 'old1', 'host' => $host, 'path' => '/', 'port' => 3000, 'https' => true, 'certificateType' => 'letsencrypt']];
        Simulator::set([
            'dokploy/dokploy1' => ['ip' => '1.1.1.1', 'domains' => $online('o1', 'blog.maisonlebrun.test') + $online('o2', 'boutique.maisonlebrun.test'), 'services' => [
                'web1' => $app('planiko-site', 'Planiko'), 'app1' => $app('planiko-app', 'Planiko'),
                'cmp1' => ['type' => 'compose', 'compose' => ['api', 'worker']] + $app('planiko-api', 'Planiko'),
                'leb1' => $app('lebrun-site', 'Maison Lebrun'), 'old1' => ['status' => 'error'] + $app('ancien-blog', 'Archives'),
            ], 'deployments' => ['web1' => $deploy('web1'), 'app1' => $deploy('app1'), 'cmp1' => $deploy('cmp1'), 'leb1' => $deploy('leb1'), 'old1' => []]],
            'dokploy/dokploy2' => ['ip' => '8.8.8.8', 'domains' => [], 'services' => [
                'rec1' => $app('planiko-recette', 'Planiko', 'staging'), 'int1' => $app('intranet-verdier', 'Verdier'), 'ver1' => $app('cote-verger', 'Côté Verger'),
            ], 'deployments' => ['rec1' => $deploy('rec1'), 'int1' => $deploy('int1'), 'ver1' => $deploy('ver1')]],
        ]);
        $coolify = fn (string $name, string $project, array $urls, array $o = []) => $o + ['kind' => 'applications', 'build_pack' => 'nixpacks', 'name' => $name, 'project' => $project, 'status' => 'running:healthy', 'urls' => $urls,
            'envs' => ['APP_NAME' => ['key' => 'APP_NAME', 'value' => $name, 'is_preview' => false]], 'deployments' => [['deployment_uuid' => "c-{$name}", 'status' => 'finished', 'created_at' => now()->addDays(40)->toIso8601ZuluString(), 'commit_message' => 'Mise à jour', 'pull_request_id' => 0]]];
        Simulator::set(['coolify/coolify' => ['ip' => '9.9.9.11', 'resources' => [
            'col1' => $coolify('colisage-suivi', 'Colisage', ['' => ['https://suivi.colisage-demo.test:3000']]),
            'sta1' => $coolify('statistiques', 'Outils', ['web' => ['https://stats.colisage-demo.test:8000'], 'worker' => []], ['kind' => 'services', 'envs' => []]),
        ]]]);
        $file = fn (int $size, string $class = 'STANDARD') => ['size' => $size, 'at' => now()->toIso8601ZuluString(), 'class' => $class];
        Simulator::set(['s3' => ['buckets' => [
            'planiko-fichiers' => ['created' => now()->subDays(200)->toIso8601ZuluString(), 'objects' => [
                'LISEZ-MOI.txt' => $file(1240), 'exports/clients 2026.csv' => $file(482000), 'exports/été/relevé+annexes.pdf' => $file(3_400_000), 'archives/2024.tar.gz' => $file(8_200_000_000, 'GLACIER'),
            ] + array_merge(...array_map(fn (int $n) => [sprintf('photos/photo-%03d.jpg', $n) => $file(900_000 + $n * 1000)], range(1, 130)))],
            'maison-lebrun-medias' => ['created' => now()->subDays(90)->toIso8601ZuluString(), 'objects' => []],
        ], 'taken' => ['deja-pris']]]);
        foreach ([['planiko.test', 410], ['maisonlebrun.test', 150], ['api-colisage.test', 236], ['cote-verger.test', 71], ['xn--caf-vallier-dbb.test', 300]] as [$f, $days]) {
            $this->registered($f, $days, 'gandi');
        }
        $this->registered('verdier-intranet.test', 95, 'infomaniak');
        $this->registered('belgarde.test', 62, 'infomaniak', false);
        foreach ([['gandi', 'Gandi'], ['infomaniak', 'Infomaniak'], ['cloudflare', 'Cloudflare'], ['dokploy', 'Serveur principal'], ['dokploy', 'Serveur recette'], ['resend', 'Resend'], ['google', 'Google Search Console'], ['s3', 'Archives et fichiers'], ['coolify', 'Serveur Coolify']] as $i => [$provider, $name]) {
            $sim = $provider === 'dokploy' ? 'dokploy'.($i - 2) : $provider;
            $data = Simulator::connection($provider, $sim);
            $data['credentials']['hook'] = Str::random(40);
            $this->c[$sim] = $this->ws->connections()->create(['name' => $name, 'status' => 'unknown', 'meta' => $provider === 's3' ? ['region' => 'fr-par'] : null] + $data);
            (new SyncConnection($this->c[$sim]->id))->handle();
            $this->c[$sim]->refresh();
        }
    }

    private function registered(string $fqdn, int $days, string $at, bool $renew = true): void
    {
        $set = fn (string $name, string $type, array $values) => ['rrset_name' => $name, 'rrset_type' => $type, 'rrset_ttl' => 3600, 'rrset_values' => $values];
        Simulator::set(["registrar/{$fqdn}" => ['expires' => now()->addDays($days)->toIso8601String(), 'autorenew' => $renew, 'ns' => $at === 'gandi' ? ['ns1.gandi.net', 'ns2.gandi.net'] : ['ns11.infomaniak.ch', 'ns12.infomaniak.ch'], 'ds' => [], 'at' => $at],
            "livedns/{$fqdn}" => ['mx' => $set('@', 'MX', ['10 mx1.boites.test.', '20 mx2.boites.test.']), 'spf' => $set('@', 'TXT', ['"v=spf1 include:_spf.boites.test ~all"'])]]);
    }

    private function domains(): void
    {
        $host = fn (string $name, string $server, string $service, int $port = 3000, array $o = []) => $o + ['name' => $name, 'target' => 'dokploy', 'connection_id' => $this->c[$server]->id, 'service_type' => 'application', 'service_id' => $service, 'port' => $port, 'path' => '/', 'certificate' => 'letsencrypt'];
        $external = fn (string $name, string $ip) => ['name' => $name, 'target' => 'external', 'address' => $ip];
        $cf = ['cloudflare' => true, 'waf' => true, 'https_strict' => true, 'monitoring' => true, 'alerts' => true];

        $this->launch('planiko.test', 'planiko.test', 'saas', 'Planiko', 'gandi', [
            $host('@', 'dokploy1', 'web1'), $host('www', 'dokploy1', 'web1', 3000, ['redirect_to' => 'planiko.test']), $host('app', 'dokploy1', 'app1'),
            $host('api', 'dokploy1', 'cmp1', 8080, ['service_type' => 'compose', 'compose_service' => 'api']),
        ], $cf + ['dnssec' => true, 'turnstile' => true, 'search_console' => true, 'preview' => true], ['enabled' => true, 'fqdn' => 'planiko.test', 'from_address' => 'bonjour@planiko.test', 'from_name' => 'Planiko'], ['tags' => ['produit'], 'renewal_price' => 17.99, 'purchase_price' => 13.19]);
        $this->launch('maisonlebrun.test', 'maisonlebrun.test', 'site', 'Maison Lebrun', 'gandi', [$host('@', 'dokploy1', 'leb1'), $host('www', 'dokploy1', 'leb1', 3000, ['redirect_to' => 'maisonlebrun.test'])],
            $cf + ['search_console' => true, 'preview' => true], [], ['client' => 'Maison Lebrun', 'tags' => ['client'], 'renewal_price' => 17.99]);
        $this->launch('api-colisage.test', 'api-colisage.test', 'api', 'Colisage', 'gandi', [$external('api', '9.9.9.9')], $cf, [], ['client' => 'Transports Oriel', 'renewal_price' => 21.6]);
        $this->launch('cote-verger.test', 'cote-verger.test', 'site', 'Côté Verger', 'gandi', [$host('@', 'dokploy2', 'ver1')], $cf + ['preview' => true, 'dnssec' => true], ['enabled' => true, 'fqdn' => 'cote-verger.test', 'from_address' => 'commandes@cote-verger.test', 'from_name' => 'Côté Verger'], ['client' => 'Côté Verger', 'renewal_price' => 17.99]);
        $this->launch('verdier-intranet.test', 'verdier-intranet.test', 'private', 'Verdier', 'infomaniak', [$host('app', 'dokploy2', 'int1')], ['monitoring' => true, 'alerts' => true, 'preview' => true], [], ['client' => 'Verdier et fils', 'renewal_price' => 14.4]);
        $this->launch('planiko-recette.test', 'planiko-recette.test', 'staging', 'Planiko', null, [$host('@', 'dokploy2', 'rec1')], ['monitoring' => true, 'preview' => true], [], ['environment' => 'staging', 'registrar_label' => 'OVHcloud', 'expires_at' => now()->addDays(200)]);
        $this->launch('studio-garance.test', 'studio-garance.test', 'site', 'Studio Garance', null, [$external('@', '9.9.9.10')], ['monitoring' => true, 'alerts' => true, 'preview' => true], [], ['client' => 'Studio Garance', 'registrar_label' => 'IONOS', 'expires_at' => now()->addDays(320), 'renewal_price' => 15.0]);
        $this->launch('belgarde.test', 'belgarde.test', 'reserved', null, 'infomaniak', [], [], [], ['notes' => 'Nom gardé pour un futur projet.', 'renewal_price' => 14.4, 'auto_renew' => false]);

        // Mise en place récente, arrêtée sur le diff mail à approuver.
        Carbon::setTestNow(now()->addDays(44)->addHours(20));
        $this->launch('xn--caf-vallier-dbb.test', 'café-vallier.test', 'site', 'Café Vallier', 'gandi', [$external('@', '9.9.9.11')], ['cloudflare' => true, 'waf' => true, 'monitoring' => true, 'preview' => true], ['enabled' => true, 'fqdn' => 'xn--caf-vallier-dbb.test', 'from_address' => 'bonjour@xn--caf-vallier-dbb.test'], ['client' => 'Café Vallier'], false);

        Template::create(['workspace_id' => $this->ws->id, 'name' => 'Client vitrine', 'config' => ['profile' => 'site', 'environment' => 'production', 'services' => $cf + ['preview' => true, 'search_console' => true], 'hosts' => ['@', 'www'], 'mail' => false]]);
    }

    /** Même chemin que l'assistant : plan, approbation, exécution, puis accord sur les diffs. @param array<int, array<string, mixed>> $hosts @param array<string, bool> $services @param array<string, mixed> $mail @param array<string, mixed> $attributes */
    private function launch(string $fqdn, string $unicode, string $profile, ?string $project, ?string $registrar, array $hosts, array $services, array $mail, array $attributes, bool $finish = true): void
    {
        $known = collect(Profiles::all())->firstWhere('id', 'custom')['services'];
        $services += array_fill_keys(array_keys($known), false);
        $config = ['fqdn' => $fqdn, 'mode' => 'connect', 'registrar_id' => $registrar ? $this->c[$registrar]->id : null, 'profile' => $profile, 'environment' => $attributes['environment'] ?? 'production', 'hosts' => $hosts, 'services' => $services, 'mail' => $mail];
        $plan = app(Planner::class)->plan($this->ws, $fqdn, $config);
        $domain = $this->ws->domains()->create($attributes + ['fqdn' => $fqdn, 'unicode' => $unicode, 'profile' => $profile, 'state' => $plan->steps === [] ? 'reserved' : 'pending', 'registrar_id' => $config['registrar_id'], 'services' => $services, 'currency' => 'EUR',
            'project_id' => $project ? $this->ws->projects()->firstOrCreate(['name' => $project], ['client' => $attributes['client'] ?? null])->id : null]);
        if ($registrar) {
            (new SyncConnection($this->c[$registrar]->id))->handle();
        }
        if ($plan->steps === []) {
            return;
        }
        $op = app(Operations::class)->start($domain, 'setup', 'Mise en place de '.$unicode, $plan, $this->user->id, true);
        for ($i = 0; $finish && $i < 12 && $op->refresh()->status !== 'succeeded'; $i++) {
            foreach ($op->steps()->where('status', 'action_required')->get() as $s) {
                $hash = data_get($s->output, 'diff_hash');
                $s->update(['input' => ($hash ? ['approved_hash' => $hash] : ['confirmed' => true]) + ($s->input ?? [])]);
                app(Runner::class)->resume($op, $s);
            }
            Carbon::setTestNow(now()->addMinutes(35));
            Artisan::call('operations:resume');
        }
        if ($finish && $op->refresh()->status !== 'succeeded') {
            throw new RuntimeException("Démo : {$fqdn} inachevé, ".$op->steps()->where('status', '!=', 'succeeded')->get()->map(fn ($s) => "{$s->key}={$s->status} {$s->message}")->implode(' ; '));
        }
    }

    private function history(): void
    {
        // Le Traefik simulé présente un certificat valable, sauf un proche de l'expiration.
        $expiry = fn (string $f) => now()->addDays($f === 'cote-verger.test' ? 11 : 63)->startOfDay();
        foreach (Host::with('domain')->where('monitor_enabled', true)->get() as $n => $h) {
            $f = $h->fqdn();
            Simulator::set(["sites/{$f}" => ['status' => $f === 'studio-garance.test' ? 503 : 200, 'certificate' => $expiry($f)->toRfc7231String()]]);
            $rows = [];
            for ($m = 30 * 1440; $m > 4; $m -= $m > 1440 ? 30 : 5) {
                $down = ($f === 'studio-garance.test' && $m < 95) || ($f === 'maisonlebrun.test' && $m > 9000 && $m < 9090);
                $rows[] = ['host_id' => $h->id, 'source' => 'local', 'status' => $down ? 'down' : 'up', 'http_status' => $down ? 503 : 200, 'latency_ms' => 70 + $n * 24 + (int) (18 * sin($m / 170 + $n)) + ($m * 7) % 23,
                    'certificate_expires_at' => $expiry($f), 'error' => $down ? 'Réponse HTTP 503.' : null, 'maintenance' => false, 'checked_at' => now()->subMinutes($m)];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                Check::insert($chunk);
            }
        }
        DB::statement("insert into check_days (host_id, day, up, total) select host_id, date(checked_at), count(*) filter (where status = 'up'), count(*) from checks group by 1, 2");
        $lebrun = Domain::where('fqdn', 'maisonlebrun.test')->sole();
        Incident::create(['domain_id' => $lebrun->id, 'host_id' => $lebrun->hosts->first()->id, 'kind' => 'down', 'dedupe_key' => 'demo', 'message' => 'maisonlebrun.test : Réponse HTTP 503.', 'started_at' => now()->subMinutes(9090), 'resolved_at' => now()->subMinutes(9000)]);
        Domain::all()->each(fn (Domain $d) => app()->call([new CheckDomain($d->id), 'handle']));
        $checker = app(Checker::class);
        Host::where('monitor_enabled', true)->get()->each(fn (Host $h) => $checker->host($h));
        Incident::where('kind', 'down')->whereNull('resolved_at')->update(['started_at' => now()->subMinutes(90)]);

        // Deux générations de captures pour la comparaison avant / après.
        foreach ([3, 0] as $day) {
            Carbon::setTestNow(now()->subDays($day));
            foreach (Host::where('preview_enabled', true)->get() as $h) {
                foreach (['desktop', 'mobile'] as $format) {
                    app()->call([new CapturePreview($h->id, $format), 'handle']);
                }
            }
            Carbon::setTestNow(now()->addDays($day));
        }
        Domain::whereHas('serviceStates', fn ($q) => $q->where('service', 'search_console'))->pluck('id')->each(fn ($id) => (new FetchSearchStats($id, 30))->handle());
        $mail = Domain::where('fqdn', 'planiko.test')->sole()->mailDomains->first();
        foreach (range(18, 1) as $i) {
            MailMessage::forceCreate(['workspace_id' => $this->ws->id, 'mail_domain_id' => $mail?->id, 'kind' => $i % 6 ? 'notification' : 'test', 'idempotency_key' => "demo-{$i}", 'remote_id' => "demo-{$i}", 'recipient' => self::EMAIL, 'status' => $i === 4 ? 'bounced' : 'delivered', 'created_at' => now()->subHours($i * 17), 'updated_at' => now()->subHours($i * 17)]);
        }
        $lebrun->maintenanceWindows()->create(['reason' => 'Migration de la base', 'starts_at' => now()->addDays(3)->setTime(21, 0), 'ends_at' => now()->addDays(3)->setTime(22, 0)]);
        Host::query()->update(['next_check_at' => now()->addMinutes(5), 'next_preview_at' => now()->addDay()]);
        Connection::query()->get()->each(fn (Connection $c) => (new SyncConnection($c->id))->handle());
        Operation::query()->where('status', 'draft')->delete();
    }
}
