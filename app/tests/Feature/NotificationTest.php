<?php

use App\Application\Monitoring\Incidents;
use App\Application\Notifications\Notifier;
use App\Jobs\SendPush;
use App\Models\Notification;
use App\Models\PushSubscription;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Minishlink\WebPush\VAPID;

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
    $this->domain = $this->ws->domains()->create(['fqdn' => 'cloche.test', 'unicode' => 'cloche.test', 'services' => ['alerts' => true]]);
    // Une paire P-256 valide tient lieu de clé d'appareil.
    $this->device = fn (string $url = 'https://web.push.apple.com/abc') => ['endpoint' => $url, 'keys' => ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]];
});

it('envoie une alerte chiffrée sur l’iPhone et ne garde aucune adresse en clair', function () {
    Http::fake(['web.push.apple.com/*' => Http::response('', 201)]);
    as_user($this->user)->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5)')->postJson('/notifications/appareils', ($this->device)())->assertNoContent();
    app(Incidents::class)->open($this->domain, null, 'expiry', 'expiry:1', 'cloche.test expire dans 5 jours.');
    Http::assertSent(fn (Request $r) => $r->url() === 'https://web.push.apple.com/abc' && str_starts_with($r->header('Authorization')[0], 'vapid ') && $r->header('Content-Encoding') === ['aes128gcm'] && ! str_contains($r->body(), 'cloche.test'));
    $d = PushSubscription::sole();
    expect($d->device)->toBe('iPhone')->and($d->last_sent_at)->not->toBeNull()->and($d->getRawOriginal('subscription'))->not->toContain('apple')
        ->and($this->ws->refresh()->getRawOriginal('push_keys'))->not->toContain('privateKey');
});

it('garde la même identité push d’un appel à l’autre', function () {
    $key = as_user($this->user)->getJson('/notifications/appareils/cle')->json('key');
    $this->travel(1)->day();
    expect(as_user($this->user->fresh())->getJson('/notifications/appareils/cle')->json('key'))->toBe($key)->and($this->ws->toArray())->not->toHaveKey('push_keys');
});

it('oublie un appareil expiré et signale un refus sans révéler son adresse', function () {
    as_user($this->user)->postJson('/notifications/appareils', ($this->device)());
    $n = Notification::create(['user_id' => $this->user->id, 'kind' => 'test', 'title' => 'T', 'body' => 'B', 'key' => 'k']);
    Http::fakeSequence('web.push.apple.com/*')->push('', 403)->push('', 410);
    $job = new SendPush(PushSubscription::sole()->id, $n->id);
    expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'code 403');
    $job->handle();
    expect(PushSubscription::count())->toBe(0);
});

it('refuse une adresse push inconnue', function (string $url) {
    as_user($this->user)->postJson('/notifications/appareils', ($this->device)($url))->assertUnprocessable();
})->with(['http://web.push.apple.com/a', 'https://127.0.0.1/a', 'https://web.push.apple.com.pirate.test/a', 'https://web.push.apple.com@10.0.0.1/a']);

it('réserve chaque notification aux personnes qui voient le domaine', function () {
    $project = $this->ws->projects()->create(['name' => 'P']);
    $inside = member($this->ws, $project->id);
    $outside = member($this->ws);
    $this->domain->update(['project_id' => $project->id]);
    foreach ([1, 2] as $_) {
        app(Notifier::class)->bell($this->ws, $this->domain, 'alert', 'Alerte', 'Texte', 'cle', '/domaines');
    }
    expect(Notification::pluck('user_id')->sort()->values()->all())->toBe([$this->user->id, $inside->id]);
    $mine = Notification::where('user_id', $inside->id)->sole();
    as_user($outside)->get("/notifications/{$mine->id}/ouvrir")->assertNotFound();
    as_user($inside)->get("/notifications/{$mine->id}/ouvrir")->assertRedirect('/domaines');
    expect($mine->refresh()->read_at)->not->toBeNull();
    // Accès retiré : la notification déjà reçue disparaît aussi.
    $inside->projects()->detach();
    as_user($inside->fresh())->getJson('/notifications/recentes')->assertJson(['unread' => 0, 'items' => []]);
    as_user($inside->fresh())->get("/notifications/{$mine->id}/ouvrir")->assertNotFound();
});

it('marque tout lu, sans toucher aux autres comptes, et ne fait plus sonner', function () {
    $other = member($this->ws);
    foreach ([$this->user, $other] as $u) {
        app(Notifier::class)->to($u, null, 'test', 'T', 'B', 'k');
    }
    as_user($this->user)->postJson('/notifications/lues')->assertNoContent();
    expect(Notification::whereNull('read_at')->pluck('user_id')->all())->toBe([$other->id]);
    as_user($this->user)->postJson('/notifications/appareils', ($this->device)());
    Http::fake();
    (new SendPush(PushSubscription::sole()->id, Notification::where('user_id', $this->user->id)->sole()->id))->handle();
    Http::assertNothingSent();
});

it('n’envoie un test qu’à soi et laisse retirer ses seuls appareils', function () {
    Queue::fake();
    $other = member($this->ws);
    as_user($other)->postJson('/notifications/appareils', ($this->device)());
    $device = PushSubscription::sole();
    as_user($this->user)->postJson('/notifications/test')->assertNoContent();
    Queue::assertNotPushed(SendPush::class);
    as_user($this->user)->delete("/notifications/appareils/{$device->id}")->assertNotFound();
    as_user($this->user)->postJson('/notifications/appareils/desactiver', ['endpoint' => $device->subscription['endpoint']])->assertNoContent();
    expect(PushSubscription::count())->toBe(1);
    as_user($other)->postJson('/notifications/appareils/desactiver', ['endpoint' => $device->subscription['endpoint']])->assertNoContent();
    expect(PushSubscription::count())->toBe(0);
});

it('prévient quand une opération attend une validation', function () {
    dokploy_server();
    $dokploy = connect($this->ws, 'dokploy');
    connect($this->ws, 'cloudflare');
    $op = launch($this->user, config_for('attente.test', ['hosts' => [['name' => '@', 'target' => 'dokploy', 'connection_id' => $dokploy->id, 'service_type' => 'application', 'service_id' => 'app1', 'port' => 3000]]]));
    expect($op->status)->toBe('action_required')->and(Notification::where('kind', 'action')->sole()->url)->toBe("/operations/{$op->id}");
});

it('ne fait pas sonner un type refusé, mais le garde dans la cloche', function () {
    Queue::fake();
    as_user($this->user)->postJson('/notifications/appareils', ($this->device)());
    as_user($this->user)->patch('/preferences', ['notifications' => ['done' => ['push' => false]]])->assertSessionHasNoErrors();
    foreach (['done', 'alert'] as $kind) {
        app(Notifier::class)->to($this->user->fresh(), null, $kind, 'T', 'B', $kind);
    }
    Queue::assertPushed(SendPush::class, 1);
    expect(Notification::count())->toBe(2);
});
