<?php

use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Demo\Simulator;
use App\Jobs\CheckDomain;
use App\Jobs\CheckHost;
use App\Jobs\FetchSearchStats;
use App\Jobs\SendNotification;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\Connection;
use App\Models\MaintenanceWindow;
use App\Models\Project;
use App\Models\PushSubscription;
use App\Models\Template;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

// Ce que fait chaque bouton des écrans, du clic jusqu'au fournisseur simulé.

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
});

/** Propriétés envoyées à l'écran. @return array<string, mixed> */
function props(string $url): array
{
    $props = [];
    as_user(test()->user)->get($url)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props) {
        $props = $page->toArray()['props'];
    });

    return $props;
}

function other_workspace(): Workspace
{
    return Workspace::create(['name' => 'Ailleurs']);
}

// --- Fiche d'un domaine et projets ----------------------------------------------------------

it('enregistre la fiche et garde une trace de l’ancienne valeur', function () {
    $d = managed($this->ws, 'fiche.test');
    $project = $this->ws->projects()->create(['name' => 'Client']);
    as_user($this->user)->patch("/domaines/{$d->id}", ['environment' => 'staging', 'client' => 'ACME', 'tags' => ['vitrine'], 'project_id' => $project->id, 'renewal_price' => 12.5])->assertSessionHasNoErrors();
    expect($d->refresh())->environment->toBe('staging')->client->toBe('ACME')->tags->toBe(['vitrine'])->project_id->toBe($project->id);
    $log = AuditLog::where('action', 'domain.updated')->sole();
    expect($log->before['client'])->toBeNull()->and($log->after['client'])->toBe('ACME');
    as_user($this->user)->patch("/domaines/{$d->id}", ['environment' => 'lune'])->assertSessionHasErrors('environment');
});

it('ne laisse pas un éditeur changer un domaine de projet', function () {
    [$mine, $other] = [$this->ws->projects()->create(['name' => 'A']), $this->ws->projects()->create(['name' => 'B'])];
    $d = managed($this->ws, 'fixe.test');
    $d->update(['project_id' => $mine->id]);
    as_user(member($this->ws, $mine->id, 'editor'))->patch("/domaines/{$d->id}", ['environment' => 'production', 'notes' => 'vu', 'project_id' => $other->id])->assertSessionHasNoErrors();
    expect($d->refresh())->project_id->toBe($mine->id)->notes->toBe('vu');
});

it('crée, renomme et supprime un projet sans toucher à ses domaines', function () {
    as_user($this->user)->post('/projets', ['name' => 'Refonte', 'client' => 'ACME'])->assertSessionHasNoErrors();
    $p = Project::sole();
    as_user($this->user)->post('/projets', ['name' => 'Refonte'])->assertSessionHasErrors('name');
    as_user($this->user)->patch("/projets/{$p->id}", ['name' => 'Refonte 2'])->assertSessionHasNoErrors();
    $d = managed($this->ws, 'garde.test');
    $d->update(['project_id' => $p->id]);
    as_user($this->user)->delete("/projets/{$p->id}")->assertRedirect();
    expect(Project::count())->toBe(0)->and($d->refresh()->project_id)->toBeNull();

    $foreign = other_workspace()->projects()->create(['name' => 'Secret']);
    as_user($this->user)->patch("/projets/{$foreign->id}", ['name' => 'Pris'])->assertNotFound();
    as_user($this->user)->delete("/projets/{$foreign->id}")->assertNotFound();
});

it('lance les contrôles demandés et refuse un hôte sans site', function () {
    $d = managed($this->ws, 'bouton.test');
    $site = $d->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1']);
    $empty = $d->hosts()->create(['name' => 'vide', 'target' => 'none']);
    Queue::fake();
    as_user($this->user)->post("/domaines/{$d->id}/controler")->assertRedirect();
    as_user($this->user)->post("/domaines/{$d->id}/hotes/{$site->id}/controler")->assertRedirect();
    as_user($this->user)->post("/domaines/{$d->id}/hotes/{$empty->id}/controler")->assertStatus(422);
    Queue::assertPushed(CheckDomain::class, 1);
    Queue::assertPushed(CheckHost::class, 1);
});

it('programme le prochain passage dès qu’un suivi est activé', function () {
    $d = managed($this->ws, 'suivi.test');
    $site = $d->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1']);
    $empty = $d->hosts()->create(['name' => 'vide', 'target' => 'none']);
    $this->freezeSecond();
    as_user($this->user)->patch("/domaines/{$d->id}/hotes/{$site->id}", ['monitor_enabled' => true, 'preview_enabled' => true])->assertSessionHasNoErrors();
    expect($site->refresh()->next_check_at->equalTo(now()))->toBeTrue()->and($site->next_preview_at->equalTo(now()))->toBeTrue()
        ->and($d->refresh()->services)->toMatchArray(['monitoring' => true, 'preview' => true]);
    as_user($this->user)->patch("/domaines/{$d->id}/hotes/{$empty->id}", ['preview_enabled' => true])->assertSessionHasErrors('preview_enabled');
});

it('signale une route Dokploy absente de la zone ou qui pointe ailleurs', function () {
    dokploy_server();
    $c = connect($this->ws, 'dokploy');
    $d = managed($this->ws, 'ecart.test', [['type' => 'A', 'name' => '@', 'content' => '9.9.9.9'], ['type' => 'A', 'name' => 'bon', 'content' => '1.1.1.1']]);
    foreach (['@' => '1.1.1.1', 'bon' => '1.1.1.1', 'absent' => '1.1.1.1', 'nom' => 'cible.test'] as $name => $address) {
        $d->hosts()->create(['name' => $name, 'target' => 'dokploy', 'connection_id' => $c->id, 'address' => $address]);
    }
    $issues = collect(props("/domaines/{$d->id}?onglet=zone")['zone']['issues'])->pluck('record', 'code')->all();
    expect($issues)->toBe(['route_mismatch' => '@', 'route_missing' => 'absent']);
});

it('filtre la liste des domaines', function (string $query, array $expected) {
    dokploy_server();
    $c = connect($this->ws, 'dokploy');
    $gandi = connect($this->ws, 'gandi');
    $project = $this->ws->projects()->create(['name' => 'Client']);
    $a = managed($this->ws, 'a.test');
    $a->update(['project_id' => $project->id, 'registrar_id' => $gandi->id, 'expires_at' => now()->addDays(20), 'services' => ['waf' => true]]);
    $a->hosts()->create(['name' => '@', 'target' => 'dokploy', 'connection_id' => $c->id, 'address' => '1.1.1.1']);
    $a->mailDomains()->create(['fqdn' => 'a.test', 'status' => 'verified']);
    $b = managed($this->ws, 'b.test');
    $b->incidents()->create(['kind' => 'down', 'dedupe_key' => 'k', 'message' => 'Panne', 'started_at' => now()]);
    $query = strtr($query, ['{projet}' => $project->id, '{gandi}' => $gandi->id, '{serveur}' => $c->id]);
    expect(array_column(props("/domaines?{$query}")['domains']['data'], 'fqdn'))->toBe($expected);
})->with([
    'incident en cours' => ['statut=incident', ['b.test']],
    'expiration proche' => ['statut=expiring', ['a.test']],
    'projet' => ['projet={projet}', ['a.test']],
    'registrar' => ['registrar={gandi}', ['a.test']],
    'registrar externe' => ['registrar=externe', ['b.test']],
    'serveur' => ['serveur={serveur}', ['a.test']],
    'avec envoi' => ['mail=oui', ['a.test']],
    'sans envoi' => ['mail=non', ['b.test']],
    'service' => ['service=waf', ['a.test']],
]);

it('filtre le journal par texte, niveau et domaine', function () {
    [$a, $b] = [managed($this->ws, 'un.test'), managed($this->ws, 'deux.test')];
    AuditLog::query()->delete();
    foreach ([[$a, 'info', '100 % prêt'], [$a, 'error', 'Panne'], [$b, 'error', 'Autre panne']] as [$d, $level, $summary]) {
        AuditLog::create(['workspace_id' => $this->ws->id, 'domain_id' => $d->id, 'action' => 'x', 'level' => $level, 'summary' => $summary]);
    }
    $found = fn (string $q) => array_column(props("/journal?{$q}")['entries']['data'], 'summary');
    // Le signe « % » est cherché tel quel, pas comme un joker.
    expect($found('q='.urlencode('%')))->toBe(['100 % prêt'])->and($found('niveau=error'))->toBe(['Autre panne', 'Panne'])
        ->and($found("niveau=error&domaine={$a->id}"))->toBe(['Panne']);
});

// --- Cloudflare et Turnstile ------------------------------------------------------------------

it('lit l’état de Cloudflare en direct et isole chaque réglage refusé', function () {
    $d = managed($this->ws, 'direct.test');
    Simulator::set(['zones/zone-direct.test/rules' => [['description' => 'Ma règle', 'action' => 'block', 'enabled' => false], ['action' => 'log']]]);
    $live = as_user($this->user)->getJson("/domaines/{$d->id}/cloudflare")->assertOk()->json();
    expect($live['ssl']['value'])->toBe('full')->and($live['dnssec']['value'])->toBe('disabled')->and($live['managed']['value'])->toBe(['Cloudflare Managed Free Ruleset'])
        ->and($live['rules']['value'])->toBe([['description' => 'Ma règle', 'action' => 'block', 'enabled' => false], ['description' => 'Sans nom', 'action' => 'log', 'enabled' => true]])
        ->and($live['traffic']['value'])->toHaveCount(7)->and($live['traffic']['value'][6]['date'])->toBe(now()->toDateString());
    Simulator::fail('#graphql#', 403);
    $live = as_user($this->user)->getJson("/domaines/{$d->id}/cloudflare")->json();
    expect($live['traffic'])->toHaveKey('error')->not->toHaveKey('value')->and($live['ssl']['value'])->toBe('full');
});

it('explique un jeton sans accès aux statistiques', function () {
    $cf = connect($this->ws, 'cloudflare');
    $cf->base_url = 'https://api.cloudflare.com/client/v4';
    // Cloudflare répond 200 avec une liste d'erreurs quand le droit Analytics manque.
    Http::fake(['api.cloudflare.com/client/v4/graphql' => Http::response(['data' => null, 'errors' => [['message' => 'not authorized']]])]);
    expect(fn () => Connectors::cloudflare($cf)->traffic('z1'))->toThrow(ApiException::class, 'Analytics');
});

it('vide le cache et le journalise', function () {
    $d = managed($this->ws, 'cache.test');
    as_user($this->user)->post("/domaines/{$d->id}/cloudflare/purger")->assertRedirect();
    expect(Simulator::log('#purge_cache#'))->toHaveCount(1)->and($d->auditLogs()->where('action', 'cloudflare.purge')->exists())->toBeTrue();
});

it('suit un widget Turnstile de la page à la suppression', function () {
    $d = managed($this->ws, 'captcha.test');
    as_user($this->user)->postJson("/domaines/{$d->id}/turnstile/secret")->assertNotFound();
    reconfigure($d, ['services' => ['cloudflare' => true, 'turnstile' => true]]);
    $state = fn () => $d->fresh()->service('turnstile');
    as_user($this->user)->postJson("/domaines/{$d->id}/turnstile/secret")->assertOk()->assertJson(['secret' => $state()->secret])->assertHeader('Cache-Control', 'no-store, private');

    as_user($this->user)->post("/domaines/{$d->id}/turnstile/controle", ['path' => '/contact'])->assertRedirect();
    expect($state())->state->toBe('action_required')->message->toContain('absente de /contact');
    Simulator::set(['sites/captcha.test' => ['body' => '<div data-sitekey="'.$state()->data['sitekey'].'"></div>']]);
    as_user($this->user)->post("/domaines/{$d->id}/turnstile/controle", ['path' => '/contact']);
    expect($state())->state->toBe('active')->message->toContain('trouvée');
    Simulator::set(['sites/captcha.test' => ['ips' => ['10.0.0.1']]]);
    as_user($this->user)->post("/domaines/{$d->id}/turnstile/controle", ['path' => '/contact'])->assertRedirect();
    expect($state()->state)->toBe('active');

    as_user($this->user)->delete("/domaines/{$d->id}/turnstile", ['confirm' => 'autre.test'])->assertSessionHasErrors('confirm');
    expect(Simulator::state()['widgets'])->toHaveCount(1);
    as_user($this->user)->delete("/domaines/{$d->id}/turnstile", ['confirm' => 'captcha.test'])->assertSessionHasNoErrors();
    expect(Simulator::state()['widgets'])->toBe([])->and($state())->toBeNull()->and($d->fresh()->services['turnstile'])->toBeFalse();
});

it('réutilise un widget Turnstile déjà présent chez Cloudflare', function () {
    $d = managed($this->ws, 'deja.test');
    reconfigure($d, ['services' => ['cloudflare' => true, 'turnstile' => true]]);
    $d->fresh()->service('turnstile')->delete();
    expect(reconfigure($d->fresh(), ['services' => ['cloudflare' => true, 'turnstile' => true]])->status)->toBe('succeeded')
        ->and(Simulator::state()['widgets'])->toHaveCount(1)->and($d->fresh()->service('turnstile')->secret)->not->toBeEmpty();
});

// --- Google ------------------------------------------------------------------------------------

it('connecte un compte Google et garde son accès durable', function () {
    config(['domainpilot.google.client_id' => null]);
    as_user($this->user)->post('/google/connexion')->assertRedirect();
    expect(session('google_state'))->toBeNull();

    config(['domainpilot.google.client_id' => 'client', 'domainpilot.google.client_secret' => 'secret-client']);
    $url = as_user($this->user)->post('/google/connexion')->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    expect($url)->toStartWith('https://accounts.google.com/')->not->toContain('secret-client')->and($q)->toMatchArray(['access_type' => 'offline', 'state' => session('google_state')]);

    $jwt = 'x.'.rtrim(strtr(base64_encode((string) json_encode(['email' => 'moi@exemple.test'])), '+/', '-_'), '=').'.y';
    Http::fake(['oauth2.googleapis.com/*' => Http::sequence()->push(['access_token' => 'a'])->push(['access_token' => 'acces', 'refresh_token' => 'durable', 'id_token' => $jwt, 'expires_in' => 3600])]);
    Queue::fake();
    $back = fn () => as_user($this->user)->withSession(['google_state' => 'etat'])->from('/connexions')->get('/google/retour?state=etat&code=abc')->assertRedirect('/connexions');
    $back();
    expect(Connection::count())->toBe(0); // sans refresh token, l'accès s'éteindrait au bout d'une heure
    $back();
    expect(Connection::sole())->name->toBe('moi@exemple.test')->credentials->toMatchArray(['access_token' => 'acces', 'refresh_token' => 'durable'])->credentials->not->toHaveKey('id_token');
});

it('renouvelle le jeton Google sans perdre l’accès durable', function () {
    $g = connect($this->ws, 'google');
    $g->update(['credentials' => ['access_token' => 'vieux', 'refresh_token' => 'durable', 'expires_at' => time() - 10]]);
    Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => Simulator::TOKEN, 'expires_in' => 3600])]);
    as_user($this->user)->post("/connexions/{$g->id}/synchroniser");
    expect($g->refresh())->status->toBe('connected')->credentials->toMatchArray(['access_token' => Simulator::TOKEN, 'refresh_token' => 'durable']);
});

it('actualise les statistiques et ne soumet que le sitemap du domaine', function () {
    $g = connect($this->ws, 'google');
    $d = managed($this->ws, 'seo.test');
    $d->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1']);
    $send = fn (string $url) => as_user($this->user)->post("/domaines/{$d->id}/seo/sitemap", ['sitemap' => $url]);
    $send('https://seo.test/sitemap.xml')->assertStatus(422); // propriété non validée
    $d->setService('search_console', 'active', null, ['connection_id' => $g->id]);
    $send('https://autre.test/sitemap.xml')->assertStatus(422);
    $send('https://www.seo.test/sitemap.xml')->assertRedirect();
    expect($d->fresh()->service('search_console')->data)->toMatchArray(['sitemap' => 'https://www.seo.test/sitemap.xml', 'connection_id' => $g->id])
        ->and(Simulator::log('#^PUT google.sim.test.*sitemaps#'))->toHaveCount(1);
    Queue::fake();
    as_user($this->user)->post("/domaines/{$d->id}/seo/actualiser", ['days' => 30])->assertRedirect();
    Queue::assertPushed(fn (FetchSearchStats $job) => $job->domainId === $d->id && $job->days === 30);
});

// --- Paramètres --------------------------------------------------------------------------------

it('ajoute, teste, coupe et retire un canal d’alerte', function () {
    Simulator::set(['hooks/crochet.test' => [], 'sites/interne.test' => ['ips' => ['192.168.1.4']]]);
    $add = fn (array $c) => as_user($this->user)->post('/parametres/canaux', $c + ['type' => 'webhook', 'label' => 'Crochet']);
    $add(['url' => 'https://interne.test/x'])->assertSessionHasErrors('url');
    $add(['type' => 'mail', 'to' => $this->user->email])->assertSessionHasErrors('to');
    $add(['url' => 'https://crochet.test/x'])->assertSessionHasNoErrors();
    $add(['type' => 'mail', 'to' => 'equipe@exemple.test'])->assertSessionHasNoErrors();
    [$hook, $mail] = Channel::orderBy('id')->get()->all();
    expect($hook->config['secret'])->toHaveLength(48)->and($mail->config)->toBe(['to' => 'equipe@exemple.test'])->and($hook->getRawOriginal('config'))->not->toContain('crochet.test');

    as_user($this->user)->post("/parametres/canaux/{$hook->id}/test")->assertRedirect();
    expect(Simulator::state()['hooks']['crochet.test'])->toHaveCount(1)->and($hook->refresh()->last_sent_at)->not->toBeNull();
    as_user($this->user)->post("/parametres/canaux/{$hook->id}/bascule");
    as_user($this->user)->post("/parametres/canaux/{$hook->id}/test");
    expect($hook->refresh()->enabled)->toBeFalse()->and(Simulator::state()['hooks']['crochet.test'])->toHaveCount(1);
    as_user($this->user)->delete("/parametres/canaux/{$hook->id}");
    expect(Channel::pluck('id')->all())->toBe([$mail->id]);

    $foreign = other_workspace()->channels()->create(['type' => 'mail', 'label' => 'X', 'config' => ['to' => 'x@y.test']]);
    foreach ([['post', '/bascule'], ['post', '/test'], ['delete', '']] as [$method, $path]) {
        as_user($this->user)->{$method}("/parametres/canaux/{$foreign->id}{$path}")->assertNotFound();
    }
});

it('envoie une alerte par email seulement si un expéditeur est choisi', function () {
    $channel = $this->ws->channels()->create(['type' => 'mail', 'label' => 'Équipe', 'config' => ['to' => 'equipe@exemple.test']]);
    SendNotification::dispatchSync($channel->id, 'Panne', 'Détail', 'k1');
    expect($channel->refresh()->last_error)->toContain('Aucun expéditeur')->and(Simulator::state()['resend']['emails'])->toBe([]);

    connect($this->ws, 'resend');
    Simulator::set(['resend/keys' => [['token' => 're_limitee']]]);
    $mail = managed($this->ws, 'alerte.test')->mailDomains()->create(['fqdn' => 'alerte.test', 'status' => 'verified', 'from_address' => 'info@alerte.test', 'key_secret' => 're_limitee']);
    $this->ws->update(['settings' => ['notification_sender' => $mail->id]]);
    SendNotification::dispatchSync($channel->id, 'Panne', 'Détail', 'k1');
    expect(array_values(Simulator::state()['resend']['emails']))->toHaveCount(1)->{0}->to->toBe(['equipe@exemple.test'])->and($channel->refresh())->last_error->toBeNull();

    (new SendNotification($channel->id, 'x', 'y', 'k2'))->failed(new RuntimeException('https://secret.test/abc'));
    expect($channel->refresh()->last_error)->toContain('Dernier envoi en échec')->not->toContain('secret.test');
});

it('ouvre le suivi quand la clé de l’expéditeur n’a pas pu être créée', function () {
    connect($this->ws, 'resend');
    $mail = managed($this->ws, 'perdu.test')->mailDomains()->create(['fqdn' => 'perdu.test', 'status' => 'verified', 'remote_id' => 'd1']);
    Simulator::fail('#^POST resend.sim.test/api-keys#', 'timeout');
    as_user($this->user)->put('/parametres/expediteur', ['sender' => $mail->id, 'from_address' => 'info@perdu.test', 'delay' => 15])->assertRedirectContains('/operations/');
    expect($mail->refresh()->key_secret)->toBeNull();
});

it('modifie le profil en gardant une adresse unique', function () {
    $other = member($this->ws);
    as_user($this->user)->patch('/parametres/profil', ['name' => 'Nouveau', 'email' => $other->email])->assertSessionHasErrors('email');
    as_user($this->user)->patch('/parametres/profil', ['name' => 'Nouveau', 'email' => 'Neuf@Exemple.test'])->assertRedirect('/parametres/profil');
    expect($this->user->refresh())->name->toBe('Nouveau')->email->toBe('neuf@exemple.test');
});

it('change le mot de passe et ferme les autres sessions', function () {
    DB::table('sessions')->insert(['id' => 'ailleurs', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);
    $put = fn (string $current) => as_user($this->user)->put('/parametres/mot-de-passe', ['current_password' => $current, 'password' => 'une-phrase-bien-longue', 'password_confirmation' => 'une-phrase-bien-longue']);
    $put('faux')->assertSessionHasErrors('current_password');
    expect(DB::table('sessions')->count())->toBe(1);
    $put('password')->assertSessionHasNoErrors();
    expect(Hash::check('une-phrase-bien-longue', $this->user->refresh()->password))->toBeTrue()->and(DB::table('sessions')->count())->toBe(0);
});

it('retire un de ses appareils, jamais celui d’un autre', function () {
    $device = fn (int $id) => PushSubscription::create(['user_id' => $id, 'device' => 'iPhone', 'endpoint_hash' => hash('sha256', (string) $id), 'subscription' => ['endpoint' => 'https://web.push.apple.com/'.$id]]);
    [$mine, $theirs] = [$device($this->user->id), $device(member($this->ws)->id)];
    as_user($this->user)->delete("/notifications/appareils/{$theirs->id}")->assertNotFound();
    as_user($this->user)->delete("/notifications/appareils/{$mine->id}")->assertRedirect();
    expect(PushSubscription::pluck('id')->all())->toBe([$theirs->id]);
});

// --- Envoi, serveurs, zone, modèles --------------------------------------------------------------

it('modifie l’expéditeur, relit Resend et renouvelle la clé', function () {
    connect($this->ws, 'resend');
    $d = managed($this->ws, 'envoi.test');
    Simulator::set(['resend/domains/d1' => ['id' => 'd1', 'name' => 'envoi.test', 'status' => 'verified', 'records' => [['record' => 'DKIM', 'type' => 'TXT', 'name' => 'k', 'value' => 'v']]]]);
    $mail = $d->mailDomains()->create(['fqdn' => 'envoi.test', 'status' => 'pending', 'remote_id' => 'd1', 'key_secret' => 're_ancienne', 'key_id' => 'key1']);
    $url = "/domaines/{$d->id}/mail/{$mail->id}";
    as_user($this->user)->patch($url, ['from_address' => 'info@autre.test'])->assertSessionHasErrors('from_address');
    as_user($this->user)->patch($url, ['from_address' => 'Info@envoi.test', 'from_name' => 'Équipe', 'key' => 're_saisie'])->assertSessionHasNoErrors();
    expect($mail->refresh())->from_address->toBe('info@envoi.test')->key_secret->toBe('re_saisie')->key_id->toBeNull();
    as_user($this->user)->post("{$url}/relire")->assertRedirect();
    expect($mail->refresh())->status->toBe('verified')->records->toHaveCount(1);
    as_user($this->user)->post("{$url}/rotation")->assertRedirectContains('/operations/');
    expect($mail->refresh()->key_secret)->toStartWith('re_sim_');
});

it('affiche les serveurs, leurs conflits et les déploiements d’un service connu', function () {
    dokploy_server();
    Simulator::set(['dokploy/dokploy/domains' => [
        ['domainId' => 'x', 'host' => 'double.test', 'path' => '/', 'applicationId' => 'app1'], ['domainId' => 'y', 'host' => 'Double.test', 'path' => '/', 'composeId' => 'cmp1'],
    ], 'dokploy/dokploy/deployments/cmp1' => [['deploymentId' => 'd1', 'title' => 'v1', 'status' => 'done', 'createdAt' => '2026-01-01'], ['deploymentId' => 'd2', 'status' => 'error', 'createdAt' => '2026-02-01']]]);
    $c = connect($this->ws, 'dokploy');
    managed($this->ws, 'double.test')->hosts()->create(['name' => '@', 'target' => 'dokploy', 'connection_id' => $c->id, 'service_id' => 'app1', 'address' => '1.1.1.1']);
    $server = props('/serveurs')['servers'][0];
    expect($server['conflicts'])->toBe(['double.test/'])->and($server['services'])->toHaveCount(2)->and($server['linked'][0]['fqdn'])->toBe('double.test');

    $get = fn (string $q, ?Connection $on = null) => as_user($this->user)->getJson('/serveurs/'.($on ?? $c)->id.'/deploiements?'.$q);
    $get('type=compose&id=cmp1')->assertOk()->assertJsonPath('deployments.0.id', 'd2')->assertJsonPath('deployments.0.title', 'Déploiement')->assertJsonPath('compose', ['web', 'worker']);
    $get('type=application&id=app1')->assertOk()->assertJsonPath('compose', []);
    $get('type=application&id=inconnu')->assertNotFound();
    $get('type=application&id=app1', $this->ws->connection('cloudflare'))->assertNotFound();
});

it('relit une zone et distingue locale, à jour et modifiée ailleurs', function () {
    $d = managed($this->ws, 'relue.test');
    as_user($this->user)->post("/domaines/{$d->id}/zone/synchroniser")->assertRedirect();
    expect($d->auditLogs()->where('action', 'dns.drift')->exists())->toBeFalse();
    Simulator::set(['zones/zone-relue.test/records/ext' => ['id' => 'ext', 'type' => 'A', 'name' => 'neuf.relue.test', 'content' => '1.0.0.9', 'ttl' => 1]]);
    as_user($this->user)->post("/domaines/{$d->id}/zone/synchroniser");
    expect($d->zone->records()->where('name', 'neuf')->exists())->toBeTrue();
    $local = $this->ws->domains()->create(['fqdn' => 'local.test', 'unicode' => 'local.test']);
    $before = count(Simulator::log());
    as_user($this->user)->post("/domaines/{$local->id}/zone/synchroniser")->assertRedirect();
    expect(Simulator::log())->toHaveCount($before);
});

it('refuse une modification de zone incomplète, périmée ou un fichier sans entrée', function () {
    $d = managed($this->ws, 'strict.test', [['type' => 'A', 'name' => '@', 'content' => '1.1.1.1']]);
    as_user($this->user)->post("/domaines/{$d->id}/zone/appliquer", ['changes' => [['op' => 'update', 'after' => ['type' => 'A', 'name' => '@', 'content' => '1.0.0.1']]], 'target_hash' => str_repeat('a', 64)])->assertSessionHasErrors('changes');
    as_user($this->user)->postJson("/domaines/{$d->id}/zone/previsualiser", ['delete' => [['type' => 'A', 'name' => 'parti', 'content' => '1.0.0.1']]])->assertJsonValidationErrors(['upsert' => 'changé ou disparu']);
    as_user($this->user)->postJson("/domaines/{$d->id}/zone/lire", ['content' => '; rien ici'])->assertJsonValidationErrors(['content' => 'Aucune entrée DNS']);
});

it('enregistre, remplace et supprime un modèle', function () {
    $save = fn (string $profile) => as_user($this->user)->post('/modeles', ['name' => 'SaaS', 'config' => ['profile' => $profile, 'hosts' => ['@', 'www']]])->assertSessionHasNoErrors();
    $save('site');
    $save('saas');
    expect(Template::sole()->config['profile'])->toBe('saas');
    as_user($this->user)->delete('/modeles/'.Template::sole()->id);
    expect(Template::count())->toBe(0);
    $foreign = Template::create(['workspace_id' => other_workspace()->id, 'name' => 'X', 'config' => []]);
    as_user($this->user)->delete("/modeles/{$foreign->id}")->assertNotFound();
});

it('refuse dans l’assistant un domaine déjà suivi ou un envoi hors du domaine', function () {
    managed($this->ws, 'suivi.test');
    as_user($this->user)->post('/domaines', config_for('suivi.test', ['plan_hash' => 'x']))->assertSessionHasErrors(['fqdn' => 'suivi.test est déjà suivi. Ouvre sa fiche pour le configurer.']);
    as_user($this->user)->postJson('/domaines/plan', config_for('neuf.test', ['mail' => ['enabled' => true, 'fqdn' => 'voisin.test']]))->assertJsonValidationErrors('mail.fqdn');
    as_user($this->user)->postJson('/domaines/plan', config_for('neuf.test', ['hosts' => [['name' => '@', 'target' => 'external', 'address' => 'pas une adresse']]]))->assertJsonValidationErrors('hosts.0.address');
    launch($this->user, config_for('neuf.test', ['project_name' => ' Atelier ', 'hosts' => [['name' => '@', 'target' => 'external', 'address' => '1.1.1.1']]]));
    expect(Project::sole()->name)->toBe('Atelier')->and($this->ws->domains()->where('fqdn', 'neuf.test')->sole()->project_id)->toBe(Project::sole()->id);
});

// --- Maintenance et monitoring --------------------------------------------------------------------

it('planifie une maintenance, annule celle à venir et termine celle en cours', function () {
    $d = managed($this->ws, 'pause.test');
    $plan = fn ($from, $to) => as_user($this->user)->post("/domaines/{$d->id}/maintenance", ['starts_at' => $from->toIso8601String(), 'ends_at' => $to->toIso8601String(), 'reason' => 'Migration']);
    $plan(now()->subDays(2), now()->subDay())->assertSessionHasErrors('ends_at');
    $plan(now()->addDay(), now()->addDays(2))->assertSessionHasNoErrors();
    $plan(now()->subHour(), now()->addHour())->assertSessionHasNoErrors();
    [$future, $current] = MaintenanceWindow::orderBy('id')->get()->all();
    expect(props('/monitoring')['windows'])->toHaveCount(2);
    foreach ([$future, $current] as $w) {
        as_user($this->user)->delete("/domaines/{$d->id}/maintenance/{$w->id}")->assertRedirect();
    }
    expect(MaintenanceWindow::sole()->is($current))->toBeTrue()->and($current->refresh()->ends_at->isAfter(now()->addSecond()))->toBeFalse();
});

it('pagine le monitoring, hôtes en panne en tête', function () {
    $d = managed($this->ws, 'flotte.test');
    foreach (range(1, 55) as $i) {
        $last = $d->hosts()->create(['name' => sprintf('h%02d', $i), 'target' => 'external', 'address' => '1.1.1.1', 'monitor_enabled' => true]);
    }
    $last->incidents()->create(['domain_id' => $d->id, 'kind' => 'down', 'dedupe_key' => 'k', 'message' => 'Panne', 'started_at' => now()]);
    $hosts = props('/monitoring')['hosts'];
    expect($hosts)->toMatchArray(['page' => 1, 'pages' => 2, 'total' => 55])->and($hosts['data'])->toHaveCount(50)->and($hosts['data'][0])->toMatchArray(['fqdn' => 'h55.flotte.test', 'down' => true])
        ->and(props('/monitoring?page=2')['hosts']['data'])->toHaveCount(5);
});

it('pagine les zones et cherche sur le serveur', function () {
    foreach (range(1, 52) as $i) {
        $this->ws->domains()->create(['fqdn' => "z{$i}.test", 'unicode' => "z{$i}.test"]);
    }
    expect(props('/zones-dns')['zones'])->toMatchArray(['page' => 1, 'pages' => 2, 'total' => 52])
        ->and(array_column(props('/zones-dns?q=z51')['zones']['data'], 'unicode'))->toBe(['z51.test'])->and(props('/zones-dns?q='.urlencode('%'))['zones']['total'])->toBe(0);
});
