<?php

use App\Application\Operations\RunOperation;
use App\Infrastructure\Demo\Simulator;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\Quote;

beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
    $this->gandi = connect($this->ws, 'gandi');
});

function buy(string $fqdn, array $o = []): array
{
    $offer = as_user(test()->user)->postJson('/domaines/devis', ['fqdn' => $fqdn, 'buy' => true])->assertOk()->json('offers.0');

    return config_for($fqdn, $o + ['mode' => 'buy', 'registrar_id' => $offer['registrar_id'], 'quote_id' => $offer['quote_id'], 'profile' => 'reserved']);
}

it('compare les prix sans inventer un renouvellement inconnu', function () {
    connect($this->ws, 'infomaniak');
    $offers = as_user($this->user)->postJson('/domaines/devis', ['fqdn' => 'libre.test', 'buy' => true])->json('offers');
    expect($offers[0])->toMatchArray(['available' => true, 'first_year' => 12, 'renewal' => 18, 'cost_3' => 48, 'cost_5' => 84, 'taxes_included' => true])
        ->and($offers[1])->toMatchArray(['first_year' => 9.5, 'renewal' => null, 'cost_3' => null, 'taxes_included' => false]);
});

it('achète un domaine seul, une seule fois, sans créer de service', function () {
    $op = launch($this->user, buy('libre.test'));
    expect($op->status)->toBe('succeeded')
        ->and(Simulator::state()['orders'])->toBe(['libre.test'])
        ->and($op->steps->pluck('key')->all())->toBe(['purchase'])
        ->and(Simulator::log('#cloudflare|resend|dokploy#'))->toBe([]);
    $d = Domain::first();
    expect($d->state)->toBe('reserved')->and($d->expires_at)->not->toBeNull();
    // Rejouer le job ne commande rien de plus.
    RunOperation::dispatchSync($op->id);
    expect(Simulator::state()['orders'])->toHaveCount(1);
});

it('réconcilie après une réponse perdue sans jamais renvoyer la commande', function () {
    $config = buy('perdu.test');
    Simulator::fail('#^POST gandi.sim.test/v5/domain/domains$#', 'lost');
    $op = launch($this->user, $config);
    expect($op->status)->toBe('waiting')->and(Simulator::state()['orders'])->toHaveCount(1);
    $op = advance($op);
    expect($op->status)->toBe('succeeded')->and(Simulator::state()['orders'])->toHaveCount(1);
});

it('reprend la commande quand seul le contrôle à blanc n’a pas répondu', function (int|string $failure) {
    $config = buy('ablanc.test');
    Simulator::fail('#^DRY gandi.sim.test#', $failure);
    $op = launch($this->user, $config);
    expect($op->status)->toBe('waiting')->and(step($op, 'purchase')->submitted_at)->toBeNull()
        ->and(step($op, 'purchase')->message)->toContain('Aucune commande envoyée')->and(Simulator::state()['orders'])->toBe([]);
    // Tant que le devis court ; au-delà, un nouvel accord est demandé.
    $this->travel(2)->minutes();
    $this->artisan('operations:resume');
    $op->refresh();
    expect($op->status)->toBe('succeeded')->and(Simulator::state()['orders'])->toBe(['ablanc.test']);
})->with(['délai dépassé' => 'timeout', 'panne' => 503, 'trop de requêtes' => 429]);

it('ne commande pas si le prix a changé', function () {
    $config = buy('cher.test');
    $plan = as_user($this->user)->postJson('/domaines/plan', $config)->json();
    Simulator::set(['prices/first' => 45.0]);
    as_user($this->user)->post('/domaines', $config + ['plan_hash' => $plan['hash'], 'confirm_fqdn' => 'cher.test', 'confirm_renewal' => true]);
    expect(Simulator::state()['orders'])->toBe([])->and(step(Operation::first(), 'purchase')->message)->toContain('Le prix a changé');
});

it('refuse un devis expiré, une confirmation incomplète ou un plan périmé', function () {
    $config = buy('strict.test');
    $plan = as_user($this->user)->postJson('/domaines/plan', $config)->json();
    as_user($this->user)->post('/domaines', $config + ['plan_hash' => $plan['hash'], 'confirm_fqdn' => 'autre.test', 'confirm_renewal' => true])->assertSessionHasErrors('confirm_fqdn');
    as_user($this->user)->post('/domaines', $config + ['plan_hash' => $plan['hash'], 'confirm_fqdn' => 'strict.test'])->assertSessionHasErrors('confirm_fqdn');
    as_user($this->user)->post('/domaines', $config + ['plan_hash' => str_repeat('0', 64), 'confirm_fqdn' => 'strict.test', 'confirm_renewal' => true])->assertSessionHasErrors('plan');
    Quote::query()->update(['expires_at' => now()->subMinute()]);
    as_user($this->user)->post('/domaines', $config + ['plan_hash' => $plan['hash'], 'confirm_fqdn' => 'strict.test', 'confirm_renewal' => true])->assertSessionHasErrors('plan');
    expect(Simulator::state()['orders'])->toBe([])->and(Domain::count())->toBe(0);
});

it('ne traite pas une disponibilité incertaine comme disponible', function () {
    $offer = as_user($this->user)->postJson('/domaines/devis', ['fqdn' => 'incertain.test', 'buy' => true])->json('offers.0');
    expect($offer['available'])->toBeNull();
    $plan = as_user($this->user)->postJson('/domaines/plan', config_for('incertain.test', ['mode' => 'buy', 'registrar_id' => $this->gandi->id, 'quote_id' => $offer['quote_id']]))->json();
    expect($plan['blocked'])->toBeTrue();
});

it('s’arrête proprement si les achats sont désactivés', function () {
    config(['domainpilot.purchases_enabled' => false]);
    $op = launch($this->user, buy('bloque.test'));
    expect($op->status)->toBe('action_required')->and(Simulator::state()['orders'])->toBe([]);
});

it('propose un parcours manuel reprenable sans API d’achat', function () {
    $this->gandi->update(['capabilities' => ['purchase' => ['available' => false]] + $this->gandi->capabilities]);
    $config = config_for('manuel.test', ['mode' => 'buy', 'registrar_id' => null, 'profile' => 'reserved', 'services' => ['monitoring' => true]]);
    $op = launch($this->user, $config);
    expect($op->status)->toBe('action_required')->and(step($op, 'monitoring')->status)->toBe('succeeded');
    as_user($this->user)->post("/operations/{$op->id}/etapes/".step($op, 'purchase')->id.'/approuver')->assertRedirect();
    expect($op->refresh()->status)->toBe('succeeded');
});

it('exige une réauthentification avant un achat', function () {
    $config = buy('reauth.test');
    $plan = as_user($this->user)->postJson('/domaines/plan', $config)->json();
    $this->flushSession();
    as_user($this->user, false)->post('/domaines', $config + ['plan_hash' => $plan['hash'], 'confirm_fqdn' => 'reauth.test', 'confirm_renewal' => true])->assertRedirect('/user/confirm-password');
    expect(Operation::count())->toBe(0);
});

/** Commande envoyée, réponse perdue, puis introuvable : personne ne sait si elle a abouti. */
function uncertain(string $fqdn): Operation
{
    $config = buy($fqdn);
    Simulator::fail('#^POST gandi.sim.test/v5/domain/domains$#', 'lost');
    Simulator::fail("#^GET gandi.sim.test/v5/domain/domains/{$fqdn}(/createstatus)?$#", 404, 50);

    return advance(launch(test()->user, $config));
}

it('garde la trace d’un achat incertain : la fiche ne peut pas être retirée puis rachetée', function () {
    expect(uncertain('double.test')->status)->toBe('action_required');
    $this->travelBack();
    $d = Domain::sole();
    as_user($this->user)->delete("/domaines/{$d->id}", ['confirm' => 'double.test'])->assertStatus(409);
    expect(Domain::count())->toBe(1)->and(Operation::sole()->hasUncertainPurchase())->toBeTrue()->and(Simulator::state()['orders'])->toHaveCount(1);
});

it('demande un nouvel accord si le renouvellement a changé, puis commande aux conditions acceptées', function () {
    $config = buy('renouv.test');
    $plan = as_user($this->user)->postJson('/domaines/plan', $config)->json();
    Simulator::set(['prices/renewal' => 99.0]);
    as_user($this->user)->post('/domaines', $config + ['plan_hash' => $plan['hash'], 'confirm_fqdn' => 'renouv.test', 'confirm_renewal' => true]);
    $op = Operation::sole();
    $s = step($op, 'purchase');
    expect(Simulator::state()['orders'])->toBe([])->and($s->status)->toBe('action_required')->and($s->message)->toContain('Le prix a changé')->toContain('99,00 EUR');
    // Un prix qui bouge encore après l'accord annule cet accord.
    Simulator::set(['prices/renewal' => 120.0]);
    as_user($this->user)->post("/operations/{$op->id}/etapes/{$s->id}/approuver", ['hash' => $s->output['diff_hash']]);
    expect(Simulator::state()['orders'])->toBe([]);
    as_user($this->user)->post("/operations/{$op->id}/etapes/{$s->id}/approuver", ['hash' => $s->refresh()->output['diff_hash']]);
    expect($op->refresh()->status)->toBe('succeeded')->and(Simulator::state()['orders'])->toBe(['renouv.test'])->and(Domain::sole()->renewal_price)->toBe(120.0)
        ->and($s->refresh()->output)->not->toHaveKey('diff_hash');
});

it('ne commande pas sur un accord périmé et exige une réauthentification pour reprendre', function () {
    config(['domainpilot.purchases_enabled' => false]);
    $op = launch($this->user, buy('vieux.test'));
    config(['domainpilot.purchases_enabled' => true]);
    $this->travel(30)->days();
    $this->flushSession();
    as_user($this->user, false)->post("/operations/{$op->id}/reprendre")->assertRedirect('/user/confirm-password');
    expect($op->refresh()->status)->toBe('action_required');
    as_user($this->user)->post("/operations/{$op->id}/reprendre")->assertRedirect();
    $s = step($op, 'purchase');
    expect(Simulator::state()['orders'])->toBe([])->and($s->status)->toBe('action_required')->and($s->message)->toContain('Le devis a expiré')->and($s->submitted_at)->toBeNull();
    as_user($this->user)->post("/operations/{$op->id}/etapes/{$s->id}/approuver", ['hash' => $s->output['diff_hash']]);
    expect(Simulator::state()['orders'])->toBe(['vieux.test'])->and($op->refresh()->status)->toBe('succeeded');
});

it('accepte un renouvellement inconnu au devis comme à la commande', function () {
    connect($this->ws, 'infomaniak');
    $offer = collect(as_user($this->user)->postJson('/domaines/devis', ['fqdn' => 'inconnu.test', 'buy' => true])->json('offers'))->firstWhere('provider', 'infomaniak');
    $op = launch($this->user, config_for('inconnu.test', ['mode' => 'buy', 'registrar_id' => $offer['registrar_id'], 'quote_id' => $offer['quote_id'], 'profile' => 'reserved']));
    expect($offer['renewal'])->toBeNull()->and($op->status)->toBe('succeeded')->and(Simulator::state()['orders'])->toBe(['inconnu.test']);
});

it('suit une création déjà en cours chez le registrar au lieu d’en commander une seconde', function () {
    $config = buy('encours.test');
    Simulator::fail('#^GET gandi.sim.test/v5/domain/domains/encours.test/createstatus$#', 200);
    $op = launch($this->user, $config);
    expect($op->status)->toBe('waiting')->and(Simulator::state()['orders'])->toBe([])->and(step($op, 'purchase')->submitted_at)->not->toBeNull();
});
