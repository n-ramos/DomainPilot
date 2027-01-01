<?php

use App\Application\Notifications\Notifier;
use App\Application\Operations\Steps\PublishResendRecords;
use App\Http\Support\Svix;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Demo\Simulator;
use App\Jobs\SyncConnection;
use App\Models\Domain;
use App\Models\MailDomain;
use App\Models\MailMessage;
use App\Models\Notification;
use App\Models\Operation;
use App\Models\WebhookEvent;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
    $this->resend = connect($this->ws, 'resend');
});

function configure_mail(Domain $d, array $mail = []): Operation
{
    $c = config_for($d->fqdn, ['services' => ['cloudflare' => true], 'mail' => $mail + ['enabled' => true]]);
    $plan = as_user(test()->user)->postJson("/domaines/{$d->id}/plan", $c)->assertOk()->json();
    as_user(test()->user)->put("/domaines/{$d->id}/configurer", $c + ['plan_hash' => $plan['hash']])->assertSessionHasNoErrors();

    return Operation::latest('id')->first();
}

function verified(string $fqdn = 'mail.test'): MailDomain
{
    $d = managed(test()->ws, $fqdn);
    $op = configure_mail($d);
    as_user(test()->user)->post("/operations/{$op->id}/etapes/".step($op, 'resend_dns')->id.'/approuver', ['hash' => step($op, 'resend_dns')->output['diff_hash']]);

    return $d->mailDomains()->sole();
}

function webhook(array $event, ?string $id = null, ?string $signature = null, ?int $time = null)
{
    $id ??= 'msg_'.Str::random(8);
    $time ??= time();
    $body = json_encode($event);

    return test()->call('POST', '/api/webhooks/resend', [], [], [], ['HTTP_SVIX_ID' => $id, 'HTTP_SVIX_TIMESTAMP' => (string) $time, 'HTTP_SVIX_SIGNATURE' => $signature ?? 'v1,'.Svix::sign(config('domainpilot.resend.webhook_secret'), $id, (string) $time, $body), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
}

it('reconnaît une clé limitée à l’envoi et bascule en parcours manuel', function () {
    $this->resend->update(['capabilities' => ['domains' => ['available' => false], 'send' => ['available' => true]]]);
    $op = configure_mail(managed($this->ws, 'restreint.test'));
    expect(step($op, 'resend_domain')->status)->toBe('action_required')->and(Simulator::state()['resend']['domains'])->toBe([]);
});

it('n’assimile pas un sous-domaine à son parent et parcourt toutes les pages', function () {
    $domains = [];
    foreach (range(1, 5) as $i) {
        $domains["d{$i}"] = ['id' => "d{$i}", 'name' => "n{$i}.test", 'status' => 'verified', 'records' => []];
    }
    $domains['d6'] = ['id' => 'd6', 'name' => 'parent.test', 'status' => 'verified', 'records' => []];
    Simulator::set(['resend/domains' => $domains, 'resend/page_size' => 2]);
    $api = Connectors::resend($this->resend);
    expect($api->domains())->toHaveCount(6)->and($api->findDomain('parent.test')['id'])->toBe('d6')->and($api->findDomain('notif.parent.test'))->toBeNull();
});

it('respecte le quota de domaines sans rien supprimer ni souscrire', function () {
    Simulator::set(['resend/domains' => ['a' => ['id' => 'a', 'name' => 'a.test', 'status' => 'verified'], 'b' => ['id' => 'b', 'name' => 'b.test', 'status' => 'verified'], 'c' => ['id' => 'c', 'name' => 'c.test', 'status' => 'verified']]]);
    Simulator::set(['resend/headers' => ['x-resend-daily-quota' => '12', 'x-resend-monthly-quota' => '340']]);
    (new SyncConnection($this->resend->id))->handle();
    $op = configure_mail(managed($this->ws, 'quota.test'));
    expect(step($op, 'resend_domain')->message)->toContain('Quota')->and(Simulator::log('#^(POST|DELETE) resend.sim.test/domains#'))->toBe([]);
});

it('ne bride pas une offre payante et affiche la consommation du compte', function () {
    Simulator::set(['resend/domains' => collect(range(1, 6))->mapWithKeys(fn ($i) => ["d{$i}" => ['id' => "d{$i}", 'name' => "n{$i}.test", 'status' => 'verified', 'records' => []]])->all(), 'resend/headers' => ['x-resend-monthly-quota' => '4200']]);
    (new SyncConnection($this->resend->id))->handle();
    as_user($this->user)->get('/messagerie')->assertInertia(fn ($p) => $p->where('limits.domains', null)->where('plan', ['free' => false, 'today' => null, 'month' => 4200]));
    expect(step(configure_mail(managed($this->ws, 'payant.test')), 'resend_domain')->status)->toBe('succeeded');
    // Une limite choisie par le propriétaire prime sur l'offre détectée.
    config(['domainpilot.resend.limits.domains' => 7]);
    expect(step(configure_mail(managed($this->ws, 'borne.test')), 'resend_domain')->message)->toContain('7 sur 7');
});

it('normalise les noms relatifs et complets, sans réception ni suivi', function () {
    $rows = [['record' => 'SPF', 'type' => 'MX', 'name' => 'send.notif', 'value' => 'feedback.amazonses.com', 'ttl' => 'Auto', 'priority' => 10], ['record' => 'DKIM', 'type' => 'TXT', 'name' => 'resend._domainkey.notif.x.test', 'value' => 'p=1', 'ttl' => 'Auto'], ['record' => 'Receiving', 'type' => 'MX', 'name' => 'notif.x.test', 'value' => 'inbound', 'ttl' => 'Auto', 'priority' => 1]];
    $r = PublishResendRecords::records($rows, 'notif.x.test', 'x.test');
    expect(array_map(fn ($x) => $x->name, $r))->toBe(['send.notif', 'resend._domainkey.notif']);
    $r = PublishResendRecords::records([['record' => 'DKIM', 'type' => 'TXT', 'name' => 'resend._domainkey', 'value' => 'p=1', 'ttl' => 'Auto']], 'x.test', 'x.test');
    expect($r[0]->name)->toBe('resend._domainkey');
});

it('conserve deux DKIM, le SPF racine et les MX de réception', function () {
    $d = managed($this->ws, 'garde.test', [['type' => 'MX', 'name' => '@', 'content' => 'mx.pro.test', 'priority' => 1], ['type' => 'TXT', 'name' => '@', 'content' => '"v=spf1 include:pro.test ~all"'], ['type' => 'TXT', 'name' => 'pro._domainkey', 'content' => '"p=pro"']]);
    $op = configure_mail($d);
    expect(array_column(step($op, 'resend_dns')->output['diff'], 'op'))->toBe(['create', 'create', 'create']);
    as_user($this->user)->post("/operations/{$op->id}/etapes/".step($op, 'resend_dns')->id.'/approuver', ['hash' => step($op, 'resend_dns')->output['diff_hash']]);
    expect($op->refresh()->status)->toBe('succeeded')->and(Simulator::published('MX', 'garde.test'))->toBe(['mx.pro.test'])->and(Simulator::published('TXT', 'garde.test'))->toBe(['v=spf1 include:pro.test ~all'])->and(Simulator::published('TXT', 'pro._domainkey.garde.test'))->toBe(['p=pro']);
});

it('ne crée pas une deuxième clé après une réponse perdue', function () {
    Simulator::fail('#^POST resend.sim.test/api-keys#', 'lost');
    $mail = verified('cle.test');
    $op = Operation::latest('id')->first();
    expect(step($op, 'resend_key')->status)->toBe('action_required')->and($mail->key_secret)->toBeNull();
    advance($op);
    expect(Simulator::log('#^POST resend.sim.test/api-keys#'))->toHaveCount(1);
});

it('envoie un seul test par demande, avec la clé limitée', function () {
    $mail = verified();
    $nonce = (string) Str::uuid();
    foreach ([1, 2] as $_) {
        as_user($this->user)->post("/domaines/{$mail->domain_id}/mail/{$mail->id}/test", ['to' => 'moi@ailleurs.test', 'nonce' => $nonce])->assertSessionHasNoErrors();
    }
    $sent = Simulator::state()['resend']['emails'];
    expect($sent)->toHaveCount(1)->and(reset($sent)['token'])->toBe($mail->key_secret)->and(MailMessage::sole()->status)->toBe('accepted');
});

it('rejoue un envoi incertain avec la même clé d’idempotence', function () {
    $mail = verified();
    Simulator::fail('#^POST resend.sim.test/emails#', 'lost');
    $body = ['to' => 'moi@ailleurs.test', 'nonce' => (string) Str::uuid()];
    as_user($this->user)->post("/domaines/{$mail->domain_id}/mail/{$mail->id}/test", $body);
    expect(MailMessage::sole()->status)->toBe('pending');
    as_user($this->user)->post("/domaines/{$mail->domain_id}/mail/{$mail->id}/test", $body);
    expect(Simulator::state()['resend']['emails'])->toHaveCount(1)->and(MailMessage::sole()->status)->toBe('accepted');
});

it('n’expose jamais la clé d’administration ni la clé d’envoi dans les pages', function () {
    $mail = verified();
    foreach (["/domaines/{$mail->domain_id}?onglet=messagerie", '/messagerie', '/connexions', '/journal', '/operations/'.Operation::first()->id] as $url) {
        expect(as_user($this->user)->get($url)->assertOk()->getContent())->not->toContain('re_test_admin_secret')->not->toContain($mail->key_secret);
    }
    as_user($this->user)->postJson("/domaines/{$mail->domain_id}/mail/{$mail->id}/cle")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJson(['secret' => $mail->key_secret]);
    expect(json_encode(DB::table('audit_logs')->get()))->not->toContain($mail->key_secret)
        ->and(json_encode(DB::table('mail_domains')->get()))->not->toContain($mail->key_secret)
        ->and(json_encode(DB::table('operation_steps')->get()))->not->toContain($mail->key_secret);
});

it('refuse un webhook mal signé, ancien ou modifié', function () {
    $e = ['type' => 'email.delivered', 'data' => ['email_id' => 'x']];
    webhook($e, signature: 'v1,'.base64_encode('faux'))->assertStatus(401);
    webhook($e, time: time() - 900)->assertStatus(401);
    expect(WebhookEvent::count())->toBe(0);
});

it('déduplique les événements et ne fait jamais régresser un état', function () {
    $m = MailMessage::create(['workspace_id' => $this->ws->id, 'kind' => 'test', 'idempotency_key' => 'k', 'remote_id' => 'em1', 'recipient' => 'a@b.test', 'status' => 'accepted']);
    $e = fn (string $t) => ['type' => $t, 'data' => ['email_id' => 'em1']];
    webhook($e('email.delivered'), 'evt1')->assertOk();
    webhook($e('email.delivered'), 'evt1')->assertOk();
    webhook($e('email.sent'), 'evt2')->assertOk();
    expect($m->refresh()->status)->toBe('delivered')->and(WebhookEvent::count())->toBe(2);
    webhook($e('email.complained'), 'evt3');
    expect($m->refresh()->status)->toBe('complained');
});

it('suit l’état du domaine envoyé par Resend, y compris un échec partiel', function () {
    $mail = verified();
    webhook(['type' => 'domain.updated', 'data' => ['id' => $mail->remote_id, 'status' => 'partially_failed']]);
    expect($mail->refresh()->status)->toBe('partially_failed');
});

it('relance par email, une seule fois, ce qui reste non lu après 5 minutes', function () {
    $sender = verified();
    Notification::query()->delete();
    $mails = fn () => array_values(Simulator::state()['resend']['emails']);
    as_user($this->user)->patch('/preferences', ['notifications' => ['visual' => ['push' => true, 'mail' => false]]])->assertSessionHasNoErrors();
    as_user($this->user)->patch('/preferences', ['notifications' => ['inconnu' => ['mail' => false]]])->assertSessionHasErrors('notifications');
    $bell = fn (string $kind, string $title) => app(Notifier::class)->to($this->user->fresh(), null, $kind, $title, 'Texte', $title);
    foreach (['Panne a' => 'alert', 'Panne b' => 'alert', 'Déjà lue' => 'alert', 'Refusée' => 'visual', 'Essai' => 'test'] as $title => $kind) {
        $bell($kind, $title);
    }
    Notification::where('key', 'Déjà lue')->update(['read_at' => now()]);
    $this->travel(6)->minutes();
    $bell('alert', 'Trop récente');
    // Sans expéditeur, rien ne part et rien n'est perdu.
    $this->artisan('notifications:mail');
    expect($mails())->toBeEmpty()->and(Notification::whereNotNull('mailed_at')->count())->toBe(0);
    $this->ws->update(['settings' => ['notification_sender' => $sender->id]]);
    $this->artisan('notifications:mail');
    as_user($this->user->fresh())->patch('/preferences', ['notifications' => ['visual' => ['mail' => true]]]);
    $this->artisan('notifications:mail');
    expect($mails())->toHaveCount(1);
    $text = json_encode($mails()[0], JSON_UNESCAPED_UNICODE);
    expect($text)->toContain('Panne a')->toContain('Panne b')->toContain($this->user->email)
        ->not->toContain('Déjà lue')->not->toContain('Refusée')->not->toContain('Essai')->not->toContain('Trop récente');
    $this->travel(5)->minutes();
    $this->artisan('notifications:mail');
    expect($mails())->toHaveCount(2)->and($mails()[1]['subject'])->toBe('Trop récente');
    as_user($this->user->fresh())->get('/notifications')->assertInertia(fn ($p) => $p->where('mail', $this->user->email));
});

it('active les alertes par email en une seule validation', function () {
    $mail = verified();
    $mail->update(['key_secret' => null, 'key_id' => null, 'from_address' => null]);
    $other = MailDomain::create(['domain_id' => managed($this->ws, 'attente.test')->id, 'fqdn' => 'attente.test', 'status' => 'pending']);
    $keys = fn () => count(Simulator::state()['resend']['keys']);
    $before = $keys();
    $save = fn (array $data) => as_user($this->user->fresh())->put('/parametres/expediteur', $data);
    $form = fn (array $over = []) => $over + ['sender' => $mail->id, 'from_address' => 'alertes@mail.test', 'from_name' => 'DomainPilot', 'delay' => 15];
    $save($form(['sender' => $other->id]))->assertStatus(422);
    $save($form(['from_address' => 'alertes@ailleurs.test', 'from_name' => 'alertes@mail.test', 'delay' => 1]))->assertSessionHasErrors(['from_address', 'from_name', 'delay']);
    expect($this->ws->fresh()->alertSender())->toBeNull()->and($keys())->toBe($before);
    $save($form())->assertSessionHasNoErrors();
    expect($this->ws->fresh()->alertSender()?->from_address)->toBe('alertes@mail.test')->and($keys())->toBe($before + 1);
    // Rejouer ne crée pas de seconde clé, couper garde la première.
    $save($form());
    $save(['sender' => null]);
    expect($this->ws->fresh()->alertSender())->toBeNull()->and($keys())->toBe($before + 1)->and($mail->fresh()->key_secret)->not->toBeNull();
    as_user($this->user->fresh())->post('/parametres/canaux', ['type' => 'mail', 'label' => 'Moi', 'to' => $this->user->email])->assertSessionHasErrors('to');
    $save($form());
    // Le délai choisi s'applique : rien à 6 minutes, un email à 16.
    Notification::query()->delete();
    $mails = fn () => count(Simulator::state()['resend']['emails']);
    app(Notifier::class)->to($this->user->fresh(), null, 'alert', 'Panne', 'Texte', 'panne');
    $sent = $mails();
    $this->travel(6)->minutes();
    $this->artisan('notifications:mail');
    expect($mails())->toBe($sent);
    $this->travel(10)->minutes();
    $this->artisan('notifications:mail');
    expect($mails())->toBe($sent + 1);
});
