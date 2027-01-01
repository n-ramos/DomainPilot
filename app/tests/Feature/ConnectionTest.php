<?php

use App\Models\Connection;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

/** Le formulaire de connexion : champs acceptés, rangement des secrets, conservation à la modification. */
beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
    // Aucun vrai fournisseur : la connexion s'enregistre, son test échoue.
    Http::fake(['*' => Http::response(['message' => 'refus'], 401)]);
});

const TITULAIRE = ['type' => 'individual', 'given' => 'Ada', 'family' => 'Martin', 'orgname' => '', 'email' => 'ada@exemple.test', 'phone' => '+33.612345678', 'streetaddr' => '1 rue du Test', 'zip' => '75001', 'city' => 'Paris', 'country' => 'FR'];

function save_connection(array $data): Connection
{
    as_user(test()->user)->post('/connexions', $data)->assertSessionHasNoErrors()->assertRedirect();

    return Connection::latest('id')->firstOrFail();
}

it('range les champs de chaque fournisseur au bon endroit', function (array $data, array $credentials, array $meta) {
    // Le formulaire envoie tous les champs connus : ceux d'un autre fournisseur sont écartés.
    $c = save_connection($data + ['name' => 'Perso', 'token' => 'jeton-secret', 'account_id' => 'abc123', 'sharing_id' => 'org-1', 'base_url' => 'https://dokploy.sim.test/api/']);
    expect(array_diff_key($c->credentials, ['hook' => 1]))->toBe($credentials)->and($c->meta)->toBe($meta)
        ->and($c->base_url)->toBe($data['provider'] === 'dokploy' ? 'https://dokploy.sim.test' : null)
        ->and(isset($c->credentials['hook']))->toBe($data['provider'] === 'dokploy');
})->with([
    'cloudflare' => [['provider' => 'cloudflare'], ['token' => 'jeton-secret'], ['account_id' => 'abc123']],
    'infomaniak' => [['provider' => 'infomaniak'], ['token' => 'jeton-secret'], ['account_id' => 'abc123']],
    'gandi' => [['provider' => 'gandi'], ['token' => 'jeton-secret'], ['sharing_id' => 'org-1']],
    'dokploy' => [['provider' => 'dokploy'], ['token' => 'jeton-secret'], []],
    'resend' => [['provider' => 'resend'], [], []],
]);

it('garde le titulaire chez Gandi seulement, chiffré', function () {
    $c = save_connection(['provider' => 'gandi', 'name' => 'Gandi', 'token' => 'jeton-secret', 'owner' => TITULAIRE]);
    expect($c->credentials['owner'])->toMatchArray(['type' => 'individual', 'given' => 'Ada', 'country' => 'FR'])->not->toHaveKey('orgname')
        ->and($c->getRawOriginal('credentials'))->not->toContain('Martin');
    as_user($this->user)->get('/connexions')->assertInertia(fn (AssertableInertia $p) => $p->where('connections.0.has_owner', true)->where('connections.0.label', 'Gandi'));
    $c = save_connection(['provider' => 'infomaniak', 'name' => 'Autre', 'token' => 'jeton-secret', 'owner' => TITULAIRE]);
    expect($c->credentials)->toBe(['token' => 'jeton-secret']);
    as_user($this->user)->post('/connexions', ['provider' => 'gandi', 'name' => 'Incomplet', 'token' => 'x', 'owner' => ['email' => 'a@b.test', 'phone' => '0612']])->assertSessionHasErrors(['owner.given', 'owner.phone']);
});

it('conserve le jeton et le webhook quand le champ reste vide', function () {
    $c = save_connection(['provider' => 'dokploy', 'name' => 'Serveur', 'token' => 'ancien-jeton', 'base_url' => 'https://dokploy.sim.test']);
    $hook = $c->credentials['hook'];
    // La même adresse, écrite autrement, n'est pas un changement.
    as_user($this->user)->patch("/connexions/{$c->id}", ['name' => 'Renommé', 'token' => '', 'base_url' => 'https://dokploy.sim.test/api/'])->assertSessionHasNoErrors();
    expect($c->refresh()->credentials)->toBe(['token' => 'ancien-jeton', 'hook' => $hook])->and($c->base_url)->toBe('https://dokploy.sim.test')->and($c->name)->toBe('Renommé');
    as_user($this->user)->patch("/connexions/{$c->id}", ['name' => 'Renommé', 'token' => 'nouveau-jeton', 'base_url' => 'https://dokploy2.sim.test'])->assertSessionHasNoErrors();
    expect($c->refresh()->credentials)->toBe(['token' => 'nouveau-jeton', 'hook' => $hook])->and($c->base_url)->toBe('https://dokploy2.sim.test');
});

it('n’envoie jamais le jeton enregistré à une nouvelle adresse', function () {
    $c = save_connection(['provider' => 'dokploy', 'name' => 'Serveur', 'token' => 'ancien-jeton', 'base_url' => 'https://dokploy.sim.test']);
    $sent = Http::recorded()->count();
    as_user($this->user)->patchJson("/connexions/{$c->id}", ['name' => 'Serveur', 'token' => '', 'base_url' => 'https://voleur.sim.test'])
        ->assertStatus(422)->assertJsonValidationErrors(['token' => 'L’adresse change']);
    expect(Http::recorded())->toHaveCount($sent)->and($c->refresh()->base_url)->toBe('https://dokploy.sim.test');
});

it('efface un champ facultatif vidé, sans toucher au reste', function (string $provider, string $field) {
    $c = save_connection(['provider' => $provider, 'name' => 'Perso', 'token' => 'jeton-secret', $field => 'abc123']);
    $c->update(['meta' => $c->meta + ['usage' => 3]]);
    as_user($this->user)->get('/connexions')->assertInertia(fn (AssertableInertia $p) => $p->where('connections.0.fields', [$field => 'abc123']));
    as_user($this->user)->patch("/connexions/{$c->id}", ['name' => 'Autre nom'])->assertSessionHasNoErrors();
    expect($c->refresh()->meta)->toBe([$field => 'abc123', 'usage' => 3]);
    as_user($this->user)->patch("/connexions/{$c->id}", ['name' => 'Perso', $field => ''])->assertSessionHasNoErrors();
    expect($c->refresh()->meta)->toBe(['usage' => 3])->and($c->credentials['token'])->toBe('jeton-secret');
})->with([['gandi', 'sharing_id'], ['cloudflare', 'account_id'], ['infomaniak', 'account_id']]);

it('explique qu’un fournisseur retiré ne peut plus être testé', function () {
    $c = save_connection(['provider' => 'gandi', 'name' => 'Ancienne', 'token' => 'jeton-secret']);
    $c->update(['provider' => 'disparu']);
    as_user($this->user)->post("/connexions/{$c->id}/synchroniser")->assertRedirect();
    expect($c->refresh()->status)->toBe('error')->and($c->last_error)->toContain('disparu')->toContain('pris en charge');
    as_user($this->user)->get('/connexions')->assertOk();
});

it('refuse un formulaire incomplet avec un message lisible', function (array $data, string $field, string $message) {
    as_user($this->user)->post('/connexions', $data + ['name' => 'Perso'])->assertSessionHasErrors([$field => $message]);
    expect(Connection::count())->toBe(0);
})->with([
    'google passe par OAuth' => [['provider' => 'google', 'token' => 'x'], 'provider', 'Ce choix n’est pas disponible.'],
    'fournisseur inconnu' => [['provider' => 'inconnu', 'token' => 'x'], 'provider', 'Ce choix n’est pas disponible.'],
    'jeton absent' => [['provider' => 'gandi'], 'token', 'Renseigne « jeton ».'],
    'adresse absente' => [['provider' => 'dokploy', 'token' => 'x'], 'base_url', 'Renseigne « adresse ».'],
    'adresse sans HTTPS' => [['provider' => 'dokploy', 'token' => 'x', 'base_url' => 'http://dokploy.sim.test'], 'base_url', 'Indique une adresse HTTPS complète.'],
    'compte invalide' => [['provider' => 'cloudflare', 'token' => 'x', 'account_id' => 'a b'], 'account_id', 'Seuls les lettres et chiffres sont acceptés.'],
]);
