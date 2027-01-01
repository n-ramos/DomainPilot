<?php

use App\Application\EnvFile;
use App\Application\Notifications\Mailer;
use App\Domain\Dns\BindFile;
use App\Infrastructure\Net\BlockedDestination;
use App\Infrastructure\Net\DnsResolver;
use App\Infrastructure\Net\SafeHttp;
use App\Jobs\SendNotification;
use App\Models\Connection;
use App\Models\User;
use App\Models\Workspace;
use Dotenv\Dotenv;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Régressions du test d'intrusion du 31/12/2026. */
function passkey_only(): User
{
    $user = User::factory()->create();
    Workspace::create(['name' => 'Espace'])->users()->attach($user, ['role' => 'owner']);
    DB::table('passkeys')->insert(['user_id' => $user->id, 'name' => 'Clé', 'credential_id' => 'abc', 'credential' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    return $user;
}

/** Destination publique factice, sans résolution réelle. */
function public_http(): SafeHttp
{
    return new SafeHttp(new class extends DnsResolver
    {
        public function addresses(string $host): array
        {
            return ['1.1.1.1'];
        }
    });
}

it('refuse le mot de passe seul quand une clé d’accès est l’unique second facteur', function () {
    config(['auth.timebox_duration' => 0]);
    $user = passkey_only();
    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors(['email' => 'Ce compte est protégé par une clé d’accès. Utilise le bouton « Utiliser une clé d’accès ».']);
    $this->assertGuest();
    // Un mauvais mot de passe ne révèle pas la clé d'accès.
    $this->post('/login', ['email' => $user->email, 'password' => 'faux'])->assertSessionHasErrors(['email' => __('auth.failed')]);
    $this->getJson('/passkeys/login/options')->assertOk()->assertJsonStructure(['options']);

    // Une fois connecté par sa clé, il peut toujours confirmer son identité avec son mot de passe.
    as_user($user, false)->post('/user/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();
    $this->get('/parametres/securite')->assertOk();
    auth()->logout();
    $this->flushSession();

    // Clé perdue : le secours en ligne de commande rouvre l'accès.
    $this->artisan('domainpilot:user', ['action' => 'reset-mfa', 'email' => $user->email])->assertSuccessful();
    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

it('garde le défi TOTP, avec ou sans clé d’accès', function () {
    $user = passkey_only();
    $user->forceFill(['two_factor_secret' => encrypt('SECRET'), 'two_factor_confirmed_at' => now()])->save();
    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
    $this->assertGuest();
});

it('annule « Rester connecté » quand une session est fermée', function () {
    config(['session.driver' => 'database']);
    $user = owner();
    $user->forceFill(['remember_token' => Str::random(60)])->save();
    $guard = auth()->guard('web');
    $cookie = [$guard->getRecallerName() => $user->id.'|'.$user->remember_token.'|'.$guard->hashPasswordForCookie($user->password)];
    $return = function () use ($cookie) {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->withCookies($cookie)->get('/domaines');
    };
    $return()->assertOk();
    DB::table('sessions')->insert(['id' => 'volee', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    as_user($user)->delete('/parametres/sessions/'.hash('sha256', 'volee'));
    $return()->assertRedirect('/login');
});

it('limite les connexions par compte même si l’adresse IP change', function () {
    config(['auth.timebox_duration' => 0]);
    $user = owner();
    $try = fn (int $i) => $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.9', 'HTTP_X_FORWARDED_FOR' => "8.8.4.{$i}"])->post('/login', ['email' => $user->email, 'password' => 'faux'])->getStatusCode();
    $codes = array_map($try, range(1, 40));
    expect(array_slice($codes, 0, 30))->not->toContain(429)->and(array_unique(array_slice($codes, 30)))->toBe([429]);
});

it('plafonne les codes à usage unique sur une heure', function () {
    $user = owner();
    $codes = [];
    foreach (range(1, 6) as $_) {
        foreach (range(1, 4) as $_) {
            $codes[] = $this->withSession(['login.id' => $user->id])->post('/two-factor-challenge', ['recovery_code' => 'faux'])->getStatusCode();
        }
        $this->travel(61)->seconds();
    }
    expect(array_search(429, $codes, true))->toBe(20);
});

it('masque la durée de vérification du mot de passe', function () {
    // Bcrypt à 12 tours prend environ 240 ms : la durée plancher doit rester nettement au-dessus.
    expect(config('auth.timebox_duration'))->toBeGreaterThanOrEqual(500000);
});

it('exige le second facteur pour Horizon', function () {
    $user = User::factory()->create();
    Workspace::create(['name' => 'Espace'])->users()->attach($user, ['role' => 'owner']);
    $this->get('/horizon')->assertRedirect('/login');
    as_user($user)->get('/horizon')->assertRedirect('/parametres/securite');
    as_user($user)->getJson('/horizon/api/jobs/failed')->assertForbidden();
    as_user(member($user->workspace()))->get('/horizon')->assertForbidden();
});

it('ne télécharge jamais une réponse compressée', function () {
    Http::fake(function ($request, $options) use (&$seen) {
        $seen = [$request->header('Accept-Encoding'), $options['decode_content']];

        return Http::response('ok');
    });
    public_http()->get('https://site.invalid/');
    expect($seen)->toBe([['identity'], false]);
});

it('refuse un hôte que curl pourrait lire autrement', function (string $url) {
    expect(fn () => public_http()->inspect($url))->toThrow(BlockedDestination::class);
})->with(['https://exemple%2etest/', 'https://127.0.0.1%20.test/', 'https://éxemple.test/', 'https://ⓔxemple.test/', "https://exemple.test\n/", 'https://a,b.test/']);

it('accepte les hôtes publics ordinaires', function (string $url) {
    expect(public_http()->inspect($url)['ips'])->not->toBeEmpty();
})->with(['https://xn--xemple-9ua.test/', 'https://A_b-c.Exemple.test/', 'https://1.1.1.1/', 'https://[2606:4700:4700::1111]/']);

it('ne montre à un membre que les connexions de ses domaines', function () {
    $user = owner();
    $ws = $user->workspace();
    dokploy_server();
    $server = connect($ws, 'dokploy', 'Serveur A');
    connect($ws, 'dokploy', 'Serveur client secret');
    $registrar = connect($ws, 'gandi', 'Gandi A');
    connect($ws, 'gandi', 'Gandi client secret');
    $project = $ws->projects()->create(['name' => 'A']);
    $ws->domains()->create(['fqdn' => 'aaa.test', 'unicode' => 'aaa.test', 'project_id' => $project->id, 'registrar_id' => $registrar->id])->hosts()->create(['name' => '@', 'target' => 'dokploy', 'connection_id' => $server->id]);
    $names = fn (User $u) => collect(as_user($u)->get('/domaines')->inertiaProps('options'))->only('registrars', 'servers')->map(fn ($c) => collect($c)->pluck('name')->sort()->values()->all())->all();
    expect($names(member($ws, $project->id)))->toBe(['registrars' => ['Gandi A'], 'servers' => ['Serveur A']])
        ->and($names(member($ws)))->toBe(['registrars' => [], 'servers' => []])
        ->and($names($user))->toBe(['registrars' => ['Gandi A', 'Gandi client secret'], 'servers' => ['Serveur A', 'Serveur client secret']]);
});

it('refuse une valeur DNS qui cacherait une autre entrée', function (string $type, string $content) {
    $user = owner();
    $domain = managed($user->workspace(), 'aaa.test');
    $record = ['type' => $type, 'name' => 'n', 'content' => $content, 'ttl' => 300];
    as_user($user)->postJson("/domaines/{$domain->id}/zone/previsualiser", ['upsert' => [$record]])->assertJsonValidationErrors('upsert.0.content');
    as_user($user)->postJson("/domaines/{$domain->id}/zone/appliquer", ['changes' => [['op' => 'create', 'after' => $record]], 'target_hash' => str_repeat('a', 64)])->assertJsonValidationErrors('changes');
})->with([['TXT', "x\nwww\t60\tIN\tA\t6.6.6.6"], ['CAA', "0 issue \"x\nmail\t60\tIN\tA\t6.6.6.6\n\""], ['TXT', "x\0y"]]);

it('ne coupe pas un TXT accentué à l’import BIND', function () {
    expect(BindFile::import("n\t60\tIN\tTXT\t\"Åland\"\n", 'aaa.test')['records'][0]->content)->toBe('Åland');
});

it('répond proprement à une saisie malformée', function () {
    $user = owner();
    $domain = managed($user->workspace(), 'aaa.test');
    $t = as_user($user);
    $t->get('/apercus/abc/image')->assertNotFound();
    $t->delete('/parametres/canaux/abc')->assertNotFound();
    $t->delete('/parametres/canaux/99999999999999999999')->assertNotFound();
    $t->delete('/user/passkeys/abc')->assertNotFound();
    foreach ([['type' => 'A'], ['type' => ['A'], 'content' => '1.1.1.1'], ['type' => 'A', 'content' => '1.1.1.1', 'name' => ['x']]] as $bad) {
        $t->postJson("/domaines/{$domain->id}/zone/appliquer", ['changes' => [['op' => 'create', 'after' => $bad]], 'target_hash' => str_repeat('a', 64)])->assertJsonValidationErrors('changes');
        $t->postJson("/domaines/{$domain->id}/zone/previsualiser", ['delete' => [$bad]])->assertJsonValidationErrors('upsert');
        $t->postJson("/domaines/{$domain->id}/zone/lire", ['content' => json_encode([$bad])])->assertJsonValidationErrors('content');
    }
    $t->postJson("/domaines/{$domain->id}/zone/lire", ['content' => '{"records":"x"}'])->assertJsonValidationErrors('content');
});

it('ne laisse pas l’adresse d’un webhook dans l’exception', function (Closure $answer, string $message) {
    $channel = owner()->workspace()->channels()->create(['type' => 'webhook', 'label' => 'c', 'config' => ['url' => 'https://hooks.invalid/T00/JETON-SECRET', 'secret' => 's']]);
    Http::fake($answer);
    try {
        (new SendNotification($channel->id, 's', 'b', 'k'))->handle(app(Mailer::class), public_http());
        $this->fail('Un échec doit lever une exception pour être retenté.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe($message)->and((string) $e)->not->toContain('JETON-SECRET');
    }
})->with([
    [fn () => fn ($r) => throw new ConnectionException('cURL error 28: timed out for '.$r->url()), 'Webhook en échec, sans réponse.'],
    [fn () => fn ($r) => Http::response('refus de '.$r->url(), 500), 'Webhook en échec, code 500.'],
]);

it('refuse le webhook Dokploy d’une connexion sans secret', function () {
    dokploy_server();
    $connection = connect(owner()->workspace(), 'dokploy');
    $this->postJson("/api/webhooks/dokploy/{$connection->id}/hook-secret", ['status' => 'success'])->assertOk();
    Connection::query()->findOrFail($connection->id)->update(['credentials' => ['token' => 'x']]);
    foreach (['%00', 'x'] as $token) {
        $this->postJson("/api/webhooks/dokploy/{$connection->id}/{$token}", ['status' => 'success'])->assertNotFound();
    }
});

it('envoie les en-têtes de sécurité sur toutes les réponses', function (string $url, int $status) {
    $r = $this->get($url)->assertStatus($status);
    expect($r->headers->get('X-Frame-Options'))->toBe('DENY')->and($r->headers->get('X-Content-Type-Options'))->toBe('nosniff')->and($r->headers->get('Content-Security-Policy'))->toContain("default-src 'self'");
})->with([['/login', 200], ['/page/inconnue', 404], ['/api/sonde/cibles', 401], ['/up', 200]]);

it('pose le même nonce dans la page et dans la politique', function (string $url) {
    $r = $this->get($url);
    preg_match("/'nonce-([^']+)'/", (string) $r->headers->get('Content-Security-Policy'), $m);
    expect($r->getContent())->toContain('nonce="'.$m[1].'"');
})->with(['/login', '/page/inconnue']);

it('n’interpole rien dans le nom d’expéditeur transmis', function () {
    $domain = managed(owner()->workspace(), 'aaa.test');
    $domain->mailDomains()->create(['fqdn' => 'aaa.test', 'status' => 'verified', 'key_secret' => 're_x', 'from_address' => 'a@aaa.test', 'from_name' => 'Prix ${APP_KEY} $5 \\o/']);
    $env = EnvFile::set('APP_KEY=secret', EnvFile::resolve($domain->refresh(), ['MAIL_FROM_NAME']));
    expect(Dotenv::parse($env)['MAIL_FROM_NAME'])->toBe('Prix ${APP_KEY} $5 \\o/');
});
