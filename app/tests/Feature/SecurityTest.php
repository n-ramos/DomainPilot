<?php

use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Dokploy\Dokploy;
use App\Infrastructure\Demo\Simulator;
use App\Models\Connection;
use App\Models\User;
use App\Models\Workspace;
use App\Providers\DemoServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
});

it('n’offre ni inscription ni réinitialisation publique', function () {
    foreach (['/register', '/forgot-password', '/email/verify'] as $url) {
        $this->get($url)->assertNotFound();
    }
    $this->get('/')->assertRedirect('/login');
});

it('montre la page de confidentialité sans connexion', function () {
    $this->get('/confidentialite')->assertOk()->assertInertia(fn ($page) => $page->component('auth/Privacy'));
});

it('limite les tentatives de connexion', function () {
    foreach (range(1, 5) as $_) {
        $this->post('/login', ['email' => $this->user->email, 'password' => 'faux']);
    }
    $this->post('/login', ['email' => $this->user->email, 'password' => 'password'])->assertStatus(429);
});

it('impose un second facteur', function () {
    $this->user->forceFill(['two_factor_confirmed_at' => null, 'two_factor_secret' => null])->save();
    as_user($this->user)->get('/')->assertRedirect('/parametres/securite');
    as_user($this->user)->get('/parametres/securite')->assertOk();
    as_user($this->user)->postJson('/domaines/plan', [])->assertForbidden();
});

it('crée un seul propriétaire en ligne de commande', function () {
    $this->artisan('domainpilot:user', ['action' => 'owner', 'email' => 'autre@exemple.test'])->assertFailed();
    DB::table('workspace_user')->delete();
    $this->artisan('domainpilot:user', ['action' => 'owner', 'email' => 'Neuf@Exemple.test'])->expectsQuestion('Mot de passe', 'un-mot-de-passe-long')->assertSuccessful();
    expect(User::where('email', 'neuf@exemple.test')->first()->isOwner())->toBeTrue();
});

it('réinitialise mot de passe et second facteur sans email', function () {
    $this->artisan('domainpilot:user', ['action' => 'password', 'email' => $this->user->email])->expectsQuestion('Mot de passe', 'nouveau-secret-long')->assertSuccessful();
    $this->artisan('domainpilot:user', ['action' => 'reset-mfa', 'email' => $this->user->email])->assertSuccessful();
    $u = $this->user->fresh();
    expect(Hash::check('nouveau-secret-long', $u->password))->toBeTrue()->and($u->hasEnabledTwoFactorAuthentication())->toBeFalse();
});

it('isole les espaces et les projets', function () {
    $mine = $this->ws->projects()->create(['name' => 'Ouvert']);
    $other = $this->ws->projects()->create(['name' => 'Fermé']);
    $a = managed($this->ws, 'ouvert.test');
    $a->update(['project_id' => $mine->id]);
    $b = managed($this->ws, 'ferme.test');
    $b->update(['project_id' => $other->id]);
    $viewer = member($this->ws, $mine->id);
    $h = $b->hosts()->create(['name' => '@', 'target' => 'external', 'address' => '1.1.1.1']);
    Storage::put('previews/x.webp', 'image');
    $p = $h->previews()->create(['format' => 'desktop', 'status' => 'success', 'file' => 'previews/x.webp', 'thumb' => 'previews/x.webp', 'hash' => 'h', 'captured_at' => now()]);

    as_user($viewer)->get("/domaines/{$a->id}")->assertOk();
    as_user($viewer)->get("/domaines/{$b->id}")->assertNotFound();
    as_user($viewer)->get("/domaines/{$b->id}/zone/export/json")->assertNotFound();
    as_user($viewer)->get("/apercus/{$p->id}/image")->assertNotFound();
    foreach (['/', '/domaines', '/zones-dns', '/monitoring', '/journal', '/messagerie', '/securite', '/search-console'] as $url) {
        expect(as_user($viewer)->get($url)->assertOk()->getContent())->not->toContain('ferme.test');
    }
    as_user($viewer)->post("/domaines/{$a->id}/zone/previsualiser", ['upsert' => []])->assertForbidden();
    foreach (['/connexions', '/serveurs', '/domaines/nouveau', '/parametres/espace'] as $url) {
        as_user($viewer)->get($url)->assertForbidden();
    }
    $editor = member($this->ws, $mine->id, 'editor');
    as_user($editor)->postJson("/domaines/{$a->id}/zone/previsualiser", ['upsert' => []])->assertOk();
    as_user($editor)->post("/domaines/{$a->id}/turnstile/secret")->assertForbidden();

    $stranger = User::factory()->withTwoFactor()->create();
    Workspace::create(['name' => 'Autre'])->users()->attach($stranger, ['role' => 'owner']);
    as_user($stranger)->get("/domaines/{$a->id}")->assertNotFound();
    as_user($this->user)->get("/apercus/{$p->id}/image")->assertOk()->assertHeader('Cache-Control', 'max-age=86400, private');
    auth()->logout();
    $this->flushSession();
    $this->get("/apercus/{$p->id}/image")->assertRedirect('/login');
});

it('refuse la connexion d’un autre espace dans une configuration', function () {
    $other = Workspace::create(['name' => 'Autre']);
    dokploy_server();
    $c = connect($other, 'dokploy');
    as_user($this->user)->postJson('/domaines/plan', config_for('x.test', ['hosts' => [['name' => '@', 'target' => 'dokploy', 'connection_id' => $c->id, 'service_type' => 'application', 'service_id' => 'app1']]]))->assertJsonValidationErrors('hosts.0.connection_id');
});

it('chiffre les jetons et ne les renvoie jamais', function () {
    Http::fake(['api.cloudflare.com/*' => Http::response(['errors' => [['message' => 'refus jeton-tres-secret']]], 403)]);
    as_user($this->user)->post('/connexions', ['provider' => 'cloudflare', 'name' => 'Perso', 'token' => 'jeton-tres-secret'])->assertRedirect();
    $raw = json_encode(DB::table('connections')->get());
    expect($raw)->not->toContain('jeton-tres-secret')->and(Connection::sole()->credentials['token'])->toBe('jeton-tres-secret')->and(Connection::sole()->last_error)->toContain('[masqué]')
        ->and(as_user($this->user)->get('/connexions')->getContent())->not->toContain('jeton-tres-secret')
        ->and(json_encode(DB::table('audit_logs')->get()))->not->toContain('jeton-tres-secret');
    $id = Connection::sole()->id;
    as_user($this->user)->patch("/connexions/{$id}", ['name' => 'Renommée', 'token' => '']);
    expect(Connection::sole()->credentials['token'])->toBe('jeton-tres-secret');
    as_user($this->user)->delete("/connexions/{$id}");
    expect(Connection::sole()->credentials)->toBeNull()->and(Connection::sole()->status)->toBe('disconnected');
});

it('refuse un serveur Dokploy sur une adresse interne', function (string $url) {
    Simulator::set(['sites/interne.test' => ['ips' => ['10.0.0.5']], 'sites/mixte.test' => ['ips' => ['1.1.1.1', '127.0.0.1']]]);
    as_user($this->user)->post('/connexions', ['provider' => 'dokploy', 'name' => 'x', 'token' => 't', 'base_url' => $url])->assertSessionHasErrors('base_url');
    expect(Connection::count())->toBe(0);
})->with(['http://1.1.1.1', 'https://127.0.0.1', 'https://169.254.169.254', 'https://interne.test', 'https://mixte.test', 'https://1.1.1.1:8443', 'https://u:p@exemple.test', 'https://[::1]']);

it('demande une réauthentification pour chaque action sensible', function () {
    $d = managed($this->ws, 'sensible.test');
    $h = $d->hosts()->create(['name' => '@', 'target' => 'external']);
    foreach ([['post', "/domaines/{$d->id}/zone/appliquer"], ['delete', "/domaines/{$d->id}"], ['post', '/connexions'], ['post', "/domaines/{$d->id}/hotes/{$h->id}/redeployer"], ['post', "/domaines/{$d->id}/turnstile/secret"], ['put', "/domaines/{$d->id}/configurer"]] as [$method, $url]) {
        as_user($this->user, false)->withSession(['auth.password_confirmed_at' => 0])->{$method}($url)->assertRedirect('/user/confirm-password');
    }
});

it('envoie des en-têtes de sécurité', function () {
    $r = $this->get('/login')->assertOk();
    expect($r->headers->get('X-Frame-Options'))->toBe('DENY')->and($r->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
});

it('refuse le mode démo hors environnement local', function () {
    $this->app['env'] = 'production';
    (new DemoServiceProvider($this->app))->register();
})->throws(RuntimeException::class);

it('ne réécrit pas la session en servant une image', function () {
    config(['session.driver' => 'database']);
    $this->get('/apercus/1/thumb')->assertRedirect('/login');
    expect(DB::table('sessions')->count())->toBe(0);
    $this->get('/login')->assertOk();
    expect(DB::table('sessions')->count())->toBe(1);
});

it('compte chaque action limitée séparément', function () {
    $user = owner();
    foreach (range(1, 12) as $_) {
        as_user($user)->postJson('/domaines/devis', []);
    }
    as_user($user)->put('/connexions/automatique', ['enabled' => false])->assertRedirect();
});

it('ferme aussi « Rester connecté » en réinitialisant le second facteur', function () {
    $this->user->forceFill(['remember_token' => 'ancien'])->save();
    $this->artisan('domainpilot:user', ['action' => 'reset-mfa', 'email' => $this->user->email])->assertSuccessful();
    expect($this->user->fresh()->remember_token)->not->toBe('ancien');
});

it('ne garde aucun jeton dans la session après un formulaire refusé', function () {
    as_user($this->user)->post('/connexions', ['provider' => 'dokploy', 'name' => '', 'base_url' => 'https://dokploy.sim.test', 'token' => 'SECRET-1', 'secret_key' => 'SECRET-2'])->assertSessionHasErrors();
    expect(json_encode(session()->all()))->not->toContain('SECRET-')->and((require config_path('session.php'))['encrypt'])->toBeTrue();
});

it('ne recopie pas le texte d’une panne de fournisseur', function () {
    $c = connect($this->ws, 'dokploy');
    $c->update(['base_url' => 'https://vrai.exemple.fr']);
    Http::fake(['vrai.exemple.fr/*' => Http::response(['message' => 'update "env" DATABASE_URL=postgres://u:motdepasse@db'], 500)]);
    expect(fn () => (new Dokploy($c))->service('compose', 'x'))->toThrow(fn (ApiException $e) => expect($e->getMessage())->toContain('indisponible')->not->toContain('motdepasse'));
});

it('redemande l’identité avant de télécharger un fichier stocké', function () {
    $c = connect($this->ws, 's3');
    as_user($this->user, false)->get("/stockage/{$c->id}/mes-fichiers/telecharger?objet=a.txt")->assertRedirect('/user/confirm-password');
});
