<?php

use App\Application\Discovery;
use App\Application\Monitoring\Checker;
use App\Application\Monitoring\Uptime;
use App\Application\Notifications\Mailer;
use App\Application\Planning\Planner;
use App\Application\Planning\Quotes;
use App\Domain\Dns\BindFile;
use App\Domain\Dns\Record;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Demo\DemoResolver;
use App\Infrastructure\Demo\Simulator;
use App\Infrastructure\Net\BlockedDestination;
use App\Infrastructure\Net\SafeHttp;
use App\Infrastructure\Net\UnresolvedHost;
use App\Jobs\CapturePreview;
use App\Jobs\CheckDomain;
use App\Jobs\FetchSearchStats;
use App\Jobs\SendPush;
use App\Jobs\SendUnreadMail;
use App\Jobs\SyncConnection;
use App\Models\Check;
use App\Models\Host;
use App\Models\MailMessage;
use App\Models\Notification;
use App\Models\Preview;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;

// Planification, connecteurs, envoi et surveillance : les cas que les parcours complets ne rencontrent pas.

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
});

// --- Planification -------------------------------------------------------------------------------

it('explique ce qui empêche un plan', function (array $config, string $message, string $level = 'error') {
    dokploy_server();
    Simulator::set(['dokploy/dokploy/ip' => null, 'dokploy/dokploy/domains' => [['domainId' => 'x', 'host' => 'plan.test', 'path' => '/', 'composeId' => 'cmp1']]]);
    $dokploy = connect($this->ws, 'dokploy');
    $config['hosts'] = array_map(fn ($h) => $h + ['connection_id' => $dokploy->id, 'service_type' => 'application', 'service_id' => 'app1'], $config['hosts'] ?? []);
    $issues = collect(app(Planner::class)->plan($this->ws, 'plan.test', $config)->issues);
    expect($issues->where('level', $level)->pluck('message')->implode("\n"))->toContain($message);
})->with([
    'Cloudflare absent' => [['services' => ['cloudflare' => true]], 'Connecte Cloudflare'],
    'hôte en double' => [['hosts' => [['name' => 'a', 'target' => 'none'], ['name' => 'a', 'target' => 'none']]], 'a.plan.test est défini deux fois'],
    'application inconnue' => [['hosts' => [['name' => '@', 'target' => 'dokploy', 'service_id' => 'autre']]], 'Choisis une application Dokploy pour plan.test'],
    'adresse du serveur inconnue' => [['hosts' => [['name' => '@', 'target' => 'dokploy']]], 'Adresse IP publique du serveur inconnue'],
    'service Compose à préciser' => [['hosts' => [['name' => '@', 'target' => 'dokploy', 'service_type' => 'compose', 'service_id' => 'cmp1']]], 'Précise le service Compose'],
    'cible absente' => [['hosts' => [['name' => '@', 'target' => 'external']]], 'Indique l’adresse ou le nom cible'],
    'adresse déjà servie' => [['hosts' => [['name' => '@', 'target' => 'dokploy', 'address' => '1.1.1.1']]], 'déjà servi par « stack »', 'warning'],
    'services Cloudflare ailleurs' => [['services' => ['waf' => true, 'dnssec' => true]], 'Le WAF, DNSSEC requiert Cloudflare'],
    'Turnstile sans droit' => [['services' => ['turnstile' => true]], 'permission « Turnstile »'],
    'Google absent' => [['services' => ['search_console' => true]], 'Connecte Google'],
    'Resend absent' => [['mail' => ['enabled' => true]], 'Connecte Resend'],
]);

it('ignore HTTPS strict sans site et refuse un expéditeur étranger au domaine', function () {
    connect($this->ws, 'resend');
    connect($this->ws, 'cloudflare');
    $plan = app(Planner::class)->plan($this->ws, 'nu.test', ['services' => ['cloudflare' => true, 'https_strict' => true], 'mail' => ['enabled' => true, 'from_address' => 'x@autre.test'], 'hosts' => [['name' => '@', 'target' => 'none']]]);
    expect(array_column($plan->issues, 'message'))->toBe(['HTTPS strict ignoré : aucun site n’est associé.', 'L’adresse d’expédition doit appartenir à nu.test.'])
        ->and(array_column($plan->steps, 'label'))->toContain('Hôte nu.test sans cible')->and(array_column($plan->steps, 'handler'))->not->toContain('https')->not->toContain('dns_ensure');
});

it('ne repropose pas un envoi déjà en service', function () {
    connect($this->ws, 'resend');
    $d = managed($this->ws, 'pret.test');
    $d->mailDomains()->create(['fqdn' => 'pret.test', 'status' => 'verified', 'key_secret' => 're_x']);
    expect(app(Planner::class)->plan($this->ws, 'pret.test', ['mail' => ['enabled' => true]], $d)->steps)->toBe([]);
});

it('compare les prix même quand un registrar ne répond pas', function () {
    connect($this->ws, 'gandi', 'En panne');
    connect($this->ws, 'infomaniak', 'Sans droit')->update(['capabilities' => []]);
    connect($this->ws, 'gandi', 'Bon', 'gandi-2');
    Simulator::fail('#gandi.sim.test.*check#', 503);
    $rows = collect(app(Quotes::class)->compare($this->ws, 'prix.test'))->keyBy('registrar');
    expect($rows['En panne'])->toHaveKey('error')->not->toHaveKey('quote_id')->and($rows['Sans droit']['error'])->toContain('indisponible')->and($rows['Bon']['first_year'])->toEqual(12);
});

// --- Comptes en ligne de commande ------------------------------------------------------------------

it('donne accès à un projet à un nouveau compte comme à un compte existant', function () {
    $project = $this->ws->projects()->create(['name' => 'Client']);
    $run = fn (array $o) => $this->artisan('domainpilot:user', $o + ['action' => 'member', 'email' => 'Lou@exemple.test', '--project' => 'Client']);
    $run(['--project' => 'Inconnu'])->expectsOutputToContain('projet existant')->assertFailed();
    $run(['--role' => 'owner'])->assertFailed();
    $run([])->expectsQuestion('Mot de passe', 'court')->assertFailed();
    expect(User::where('email', 'lou@exemple.test')->exists())->toBeFalse();
    $run(['--name' => 'Lou'])->expectsQuestion('Mot de passe', 'une-phrase-bien-longue')->assertSuccessful();
    $run(['--role' => 'editor'])->assertSuccessful(); // compte existant : aucun mot de passe demandé
    $lou = User::where('email', 'lou@exemple.test')->sole();
    expect($lou->isOwner())->toBeFalse()->and($lou->projects()->sole()->is($project))->toBeTrue()->and($lou->projects()->sole()->pivot->role)->toBe('editor');
});

it('refuse une adresse invalide ou un compte inconnu', function () {
    Workspace::query()->delete();
    $this->artisan('domainpilot:user', ['action' => 'owner', 'email' => 'pas-une-adresse'])->expectsQuestion('Mot de passe', 'une-phrase-bien-longue')->assertFailed();
    $this->artisan('domainpilot:user', ['action' => 'password', 'email' => 'absent@exemple.test'])->expectsOutputToContain('Compte introuvable')->assertFailed();
    expect(Workspace::count())->toBe(0);
});

// --- Connecteurs --------------------------------------------------------------------------------------

it('n’avale pas une erreur du fournisseur en la prenant pour une absence', function (string $provider, string $method, array $args, string $path) {
    $api = Connectors::for(connect($this->ws, $provider));
    Simulator::set(['livedns/x.test' => []]);
    Simulator::fail($path, 403);
    expect(fn () => $api->{$method}(...$args))->toThrow(ApiException::class, 'droits insuffisants');
})->with([
    'état de commande Gandi' => ['gandi', 'orderStatus', ['x.test'], '#createstatus#'],
    'zone Gandi' => ['gandi', 'findZone', ['x.test'], '#livedns#'],
    'jeu Gandi' => ['gandi', 'applyChange', ['x.test', 'x.test', ['op' => 'create', 'before' => null, 'after' => ['type' => 'A', 'name' => '@', 'content' => '1.1.1.1']]], '#^GET .*records/#'],
    'domaine Infomaniak' => ['infomaniak', 'domain', ['x.test'], '#domains#'],
    'zone Infomaniak' => ['infomaniak', 'findZone', ['x.test'], '#zones#'],
]);

it('lit une zone LiveDNS aux cibles relatives et laisse les types inconnus', function () {
    $set = fn (string $name, string $type, string $value) => ['rrset_name' => $name, 'rrset_type' => $type, 'rrset_ttl' => 300, 'rrset_values' => [$value]];
    Simulator::set(['livedns/relatif.test' => ['a' => $set('www', 'CNAME', 'app'), 'b' => $set('@', 'ALIAS', 'x.test.'), 'c' => $set('@', 'MX', '10 mx.hote.test.')]]);
    $records = Connectors::dns(connect($this->ws, 'gandi'))->records('relatif.test', 'relatif.test');
    expect(array_map(fn (Record $r) => [$r->type, $r->content], $records))->toBe([['CNAME', 'app.relatif.test'], ['MX', 'mx.hote.test']]);
});

it('signale un DNSSEC géré par Infomaniak', function () {
    $c = connect($this->ws, 'infomaniak');
    $domain = fn (array $ds) => Simulator::set(['registrar/ik.test' => ['expires' => now()->addYear()->toIso8601String(), 'autorenew' => true, 'ns' => [], 'ds' => $ds, 'at' => 'infomaniak']]);
    $domain([]);
    expect(Connectors::registrar($c)->dsRecords('ik.test'))->toBe([]);
    $domain(['x']);
    expect(Connectors::registrar($c)->dsRecords('ik.test'))->toHaveCount(1);
});

it('distingue un droit refusé d’un fournisseur momentanément en panne', function () {
    Simulator::fail('#webResource#', 403);
    expect(connect($this->ws, 'google', 'A')->capabilities['site_verification'])->toMatchArray(['available' => false, 'note' => 'Autorisation Site Verification absente.']);
    Simulator::fail('#webResource#', 503);
    expect(connect($this->ws, 'google', 'B')->capabilities['site_verification']['note'])->toContain('pour le moment');
});

it('comprend les refus propres à Resend', function () {
    $c = connect($this->ws, 'resend');
    $c->update(['base_url' => null]); // vraie adresse, interceptée par Http::fake
    $reply = [['name' => 'restricted_api_key'], 401];
    Http::fake(function () use (&$reply) {
        return Http::response(...$reply);
    });
    $test = fn () => Connectors::resend($c)->test();
    $send = fn () => Connectors::resend($c)->withSendingKey('re_x')->send('a@x.test', 'b@x.test', 'S', 'T', 'k');
    expect($test()['domains']['available'])->toBeFalse()->and($test()['send']['available'])->toBeTrue();
    $reply = [['name' => 'daily_quota_exceeded'], 429];
    expect($send)->toThrow(ApiException::class, 'quota journalier');
    $reply = [['name' => 'monthly_quota_exceeded'], 429];
    expect($send)->toThrow(ApiException::class, 'quota mensuel');
    $reply = [['message' => 'non'], 403];
    expect($test()['keys']['available'])->toBeFalse();
    $reply = [[], 500];
    expect($test)->toThrow(ApiException::class, 'momentanément');
    $reply = [['id' => 'm1'], 200, ['x-resend-daily-quota' => '7', 'x-resend-monthly-quota' => '40']];
    expect($send())->toBe('m1')->and($c->refresh()->meta['usage'])->toEqual(['free' => true, 'month' => 40, 'today' => 7]);
    config(['domainpilot.resend.admin_key' => null]);
    expect($test)->toThrow(ApiException::class, 'RESEND_ADMIN_API_KEY');
});

it('n’interroge que le DNS public hors du domaine réservé', function () {
    // « .invalid » est réservé : ces lectures réelles restent vides, avec ou sans réseau.
    $dns = new DemoResolver;
    expect($dns->addresses('hote.invalid'))->toBe([])->and($dns->txt('hote.invalid'))->toBe([])->and($dns->nameservers('hote.invalid'))->toBe([]);
});

it('retrouve les zones Cloudflare et annule un retrait quand on importe de nouveau', function () {
    foreach (['neuve' => 'pending', 'prete' => 'active'] as $name => $status) {
        Simulator::set(["zones/{$name}" => Simulator::zone($name, "{$name}.test", $status)]);
    }
    connect($this->ws, 'cloudflare');
    Discovery::ignore($this->ws, ['prete.test', 'www.prete.test', 'autre.test']);
    expect(array_column(app(Discovery::class)->candidates($this->ws), 'cloudflare', 'fqdn'))->toEqual(['neuve.test' => 'pending', 'prete.test' => 'active']);
    as_user($this->user)->post('/domaines/import', ['domains' => ['prete.test']])->assertSessionHasNoErrors();
    expect($this->ws->domains()->pluck('fqdn')->all())->toBe(['prete.test'])->and($this->ws->refresh()->setting('ignored'))->toBe(['autre.test']);
});

// --- Envoi et notifications ------------------------------------------------------------------------------

it('n’envoie rien sans domaine vérifié, avec une adresse étrangère ou après un résultat incertain', function () {
    connect($this->ws, 'resend');
    $mail = managed($this->ws, 'poste.test')->mailDomains()->create(['fqdn' => 'poste.test', 'status' => 'pending', 'from_address' => 'info@poste.test', 'key_secret' => 're_x']);
    $send = fn () => app(Mailer::class)->send($mail, 'test', 'a@b.test', 'S', 'T', 'cle');
    expect($send)->toThrow(ApiException::class, 'non vérifié');
    $mail->update(['status' => 'verified', 'from_address' => 'info@autre.test']);
    expect($send)->toThrow(ApiException::class, 'doit appartenir');
    $mail->update(['from_address' => 'info@poste.test']);
    Simulator::fail('#emails#', 'lost');
    expect($send)->toThrow(ApiException::class);
    $this->travel(24)->hours();
    expect($send()->status)->toBe('unknown')->and(MailMessage::count())->toBe(1)->and(Simulator::log('#emails#'))->toHaveCount(1);
});

it('abandonne un rappel devenu inutile', function () {
    connect($this->ws, 'resend');
    $n = Notification::create(['user_id' => $this->user->id, 'kind' => 'test', 'title' => 'T', 'body' => 'B', 'key' => 'k']);
    SendUnreadMail::dispatchSync($this->user->id, [$n->id]); // aucun expéditeur
    $mail = managed($this->ws, 'rappel.test')->mailDomains()->create(['fqdn' => 'rappel.test', 'status' => 'verified', 'from_address' => 'info@rappel.test', 'key_secret' => 're_x']);
    $this->ws->update(['settings' => ['notification_sender' => $mail->id]]);
    $n->update(['read_at' => now()]);
    SendUnreadMail::dispatchSync($this->user->id, [$n->id]); // lu entre-temps
    expect(MailMessage::count())->toBe(0);
});

it('retient la date d’un échec push sans son motif', function () {
    $device = PushSubscription::create(['user_id' => $this->user->id, 'device' => 'iPhone', 'endpoint_hash' => 'h', 'subscription' => ['endpoint' => 'https://web.push.apple.com/prive']]);
    (new SendPush($device->id, 1))->failed(new RuntimeException('https://web.push.apple.com/prive'));
    expect($device->refresh()->last_error)->toContain('Dernier envoi en échec')->not->toContain('apple');
});

it('ignore une tâche dont l’objet a été supprimé entre-temps', function () {
    CheckDomain::dispatchSync(999);
    FetchSearchStats::dispatchSync(999, 30);
    $c = connect($this->ws, 'cloudflare');
    $c->update(['status' => 'disconnected']);
    $calls = count(Simulator::log());
    SyncConnection::dispatchSync($c->id);
    expect(Simulator::log())->toHaveCount($calls)->and($c->refresh()->status)->toBe('disconnected');
});

// --- Surveillance et aperçus --------------------------------------------------------------------------------

it('donne la vraie raison d’un contrôle sans réponse', function (Throwable $e, string $status, string $error) {
    $h = managed($this->ws, 'sonde.test')->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1', 'monitor_enabled' => true]);
    $this->mock(SafeHttp::class)->shouldReceive('get')->andThrow($e);
    expect(app(Checker::class)->host($h))->status->toBe($status)->error->toContain($error);
})->with([
    'adresse interdite' => [fn () => new BlockedDestination('Adresse privée.'), 'unknown', 'Adresse privée'],
    'nom introuvable' => [fn () => new UnresolvedHost('x'), 'down', 'Résolution DNS impossible'],
    'page trop lourde' => [fn () => new ConnectionException('cURL error 42: Operation aborted by callback'), 'up', 'plus de 5 Mo'],
    'certificat' => [fn () => new ConnectionException('cURL error 60: SSL certificate problem'), 'down', 'Certificat TLS refusé'],
    'délai' => [fn () => new ConnectionException('cURL error 28: Operation timed out'), 'down', 'Délai dépassé'],
    'refus' => [fn () => new ConnectionException('cURL error 7: Failed to connect'), 'down', 'Connexion impossible'],
]);

it('dit quand un nom ne se résout pas', function () {
    Simulator::set(['sites/perdu.test' => ['ips' => []]]);
    expect(fn () => app(SafeHttp::class)->get('https://perdu.test/'))->toThrow(UnresolvedHost::class, 'ne se résout pas');
});

/** @param list<array{string, string, bool}> $checks date, état, maintenance */
function measure(Host $h, array $checks): void
{
    foreach ($checks as [$at, $status, $maintenance]) {
        Check::create(['host_id' => $h->id, 'checked_at' => $at, 'status' => $status, 'maintenance' => $maintenance]);
    }
}

it('résume chaque jour sans compter maintenance ni mesure inconnue', function () {
    $this->travelTo('2026-06-15 12:00:00');
    $h = managed($this->ws, 'jour.test')->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1']);
    measure($h, [['2026-06-14 10:00:00', 'up', false], ['2026-06-14 11:00:00', 'down', false], ['2026-06-14 12:00:00', 'down', true], ['2026-06-15 09:00:00', 'unknown', false], ['2026-06-15 10:00:00', 'up', false], ['2026-06-15 11:00:00', 'up', false]]);
    expect(DB::table('check_days')->orderBy('day')->get(['day', 'up', 'total'])->map(fn ($r) => (array) $r)->all())->toEqual([['day' => '2026-06-14', 'up' => 1, 'total' => 2], ['day' => '2026-06-15', 'up' => 2, 'total' => 2]])
        ->and((float) Uptime::percent([$h->id])[$h->id])->toBe(75.0);
});

it('reprend l’historique existant à la migration, puis l’oublie avec l’âge', function () {
    $h = managed($this->ws, 'reprise.test')->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1']);
    measure($h, [[now()->subDay()->toDateTimeString(), 'up', false], [now()->subDay()->toDateTimeString(), 'down', false], [now()->subDay()->toDateTimeString(), 'down', true]]);
    $migration = require database_path('migrations/2027_01_01_000000_create_check_days_table.php');
    $migration->down();
    $migration->up();
    expect((array) DB::table('check_days')->sole(['up', 'total']))->toEqual(['up' => 1, 'total' => 2]);
    $this->travel(2)->years();
    $this->artisan('data:prune')->assertSuccessful();
    expect(DB::table('check_days')->count())->toBe(0);
});

it('garde la dernière image quand la capture échoue', function () {
    $h = managed($this->ws, 'image.test')->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1', 'preview_enabled' => true]);
    Simulator::fail('#renderer#', 'timeout');
    CapturePreview::dispatchSync($h->id, 'desktop');
    expect(Preview::sole())->status->toBe('failed')->reason->toContain('injoignable');
    config(['domainpilot.previews.max_bytes_per_project' => 10]);
    CapturePreview::dispatchSync($h->id, 'desktop');
    expect(Preview::sole())->status->toBe('failed')->reason->toContain('Limite de stockage');
});

// --- Droits et transport -----------------------------------------------------------------------------------------

it('refuse à un propriétaire de modifier le domaine d’un autre espace', function () {
    $foreign = Workspace::create(['name' => 'Ailleurs'])->domains()->create(['fqdn' => 'voisin.test', 'unicode' => 'voisin.test']);
    expect(Gate::forUser($this->user)->allows('update', $foreign))->toBeFalse();
    as_user($this->user)->patch("/domaines/{$foreign->id}", ['environment' => 'production'])->assertNotFound();
});

it('n’impose HTTPS au navigateur que sur une connexion déjà chiffrée', function () {
    $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
    $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});

it('refuse un fichier de zone démesuré', function () {
    expect(fn () => BindFile::import(str_repeat('a', 1_000_001), 'x.test'))->toThrow(InvalidArgumentException::class, 'trop volumineux');
});
