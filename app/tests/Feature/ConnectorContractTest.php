<?php

use App\Domain\Dns\Record;
use App\Domain\Dns\ZoneDiff;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connector;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\DnsProvider;
use App\Infrastructure\Connectors\Platform;
use App\Infrastructure\Connectors\Registrar;
use App\Infrastructure\Demo\Simulator;
use App\Jobs\SyncConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/*
 * Contrat commun : s'applique de lui-même à chaque fournisseur de Connectors::MAP, le vrai adaptateur face à son double.
 * Un nouveau fournisseur n'a rien à ajouter ici.
 */
beforeEach(function () {
    $this->user = owner();
    $this->ws = $this->user->workspace();
});

$all = array_keys(Connectors::MAP);
$registrars = Connectors::with(Registrar::class);
$dns = Connectors::with(DnsProvider::class);
$platforms = Connectors::with(Platform::class);

/** Enregistre un domaine par le connecteur lui-même : aucun format propre au double n'est supposé. */
function registered_at(string $provider, string $fqdn): Registrar
{
    $registrar = Connectors::registrar(connect(test()->ws, $provider));
    $registrar->order($fqdn, $registrar->check($fqdn), true);

    return $registrar;
}

/** @return array<string, mixed> */
function change(string $op, ?Record $before, ?Record $after): array
{
    return ['op' => $op, 'before' => $before?->toArray(), 'after' => $after?->toArray()];
}

it('se décrit entièrement', function (string $provider) {
    $class = Connectors::MAP[$provider];
    expect(strlen($provider))->toBeLessThanOrEqual(30)
        ->and($class::LABEL)->not->toBe('')->and($class::TEXT)->not->toBe('')->and($class::DOCS)->toStartWith('https://')
        ->and($class::ICON)->toBeIn(['globe', 'cloud', 'server', 'mail', 'search', 'storage'])
        ->and(Simulator::double($provider))->not->toBeNull('Double de démo absent : '.$class.'Demo');
    // L'adresse vient de la classe ou du formulaire.
    expect(str_starts_with($class::BASE, 'https://') || isset($class::FIELDS['base_url']))->toBeTrue();
    // Clés réservées au formulaire et au rangement de la connexion.
    expect(array_intersect(array_keys($class::FIELDS), ['provider', 'name', 'owner', 'hook', 'access_token', 'refresh_token', 'expires_at']))->toBe([]);
    foreach ($class::FIELDS as $key => $field) {
        expect($field['label'])->not->toBe('');
        if (preg_match('/token|secret|key|password/i', $key)) {
            expect($field['secret'] ?? false)->toBeTrue("Le champ {$key} doit être déclaré secret.");
        }
    }
    if ($class::NAMESERVERS !== null) {
        expect(preg_match($class::NAMESERVERS, 'ns1.ailleurs.test'))->toBe(0)->and(is_subclass_of($class, DnsProvider::class))->toBeTrue();
    }
})->with($all);

it('laisse les zones Cloudflare hors du suivi par serveurs de noms', function () {
    expect(Connectors::MAP['cloudflare']::NAMESERVERS)->toBeNull();
});

it('annonce des capacités connues et ne modifie rien en lisant', function (string $provider) {
    $c = connect($this->ws, $provider);
    expect($c->last_error)->toBeNull()->and($c->status)->toBe('connected')->and($c->capabilities)->not->toBe([]);
    foreach ($c->capabilities as $key => $capability) {
        expect(Connector::CAPABILITIES)->toHaveKey($key);
        expect($capability['available'] || ($capability['note'] ?? '') !== '')->toBeTrue("La capacité {$key} est refusée sans explication.");
    }
    // Lues par can() dans l'application : une clé oubliée masquerait la fonction sans rien dire.
    $class = Connectors::MAP[$provider];
    $expected = [...(is_subclass_of($class, Registrar::class) ? ['domains', 'availability', 'purchase', 'nameservers', 'dnssec'] : []), ...(is_subclass_of($class, DnsProvider::class) ? ['dns'] : [])];
    expect(array_values(array_diff($expected, array_keys($c->capabilities))))->toBe([], 'Capacités à annoncer dans test(), même refusées.');
    $read = fn () => array_diff_key(Simulator::state(), ['log' => 1]);
    $before = $read();
    (new SyncConnection($c->id))->handle();
    expect($read())->toBe($before);
})->with($all);

it('ne laisse sortir aucun secret par une erreur', function (string $provider, int $status) {
    $data = Simulator::connection($provider);
    $secrets = [];
    foreach ($data['credentials'] as $key => $value) {
        if (is_string($value)) {
            $secrets[$key] = $data['credentials'][$key] = "secret-{$key}-a1b2c3";
        }
    }
    config(['domainpilot.resend.admin_key' => $secrets['admin'] = 'secret-admin-a1b2c3']);
    $echo = 'Refus de '.implode(' et ', $secrets);
    Http::fake(['*' => Http::response(['message' => $echo, 'errors' => [['message' => $echo]], 'error' => ['message' => $echo, 'description' => $echo]], $status)]);
    // Vraie adresse du fournisseur, interceptée par Http::fake ; « .invalid » si elle vient du formulaire.
    $c = $this->ws->connections()->create(['name' => 'Perso', 'status' => 'unknown', 'base_url' => Connectors::MAP[$provider]::BASE ?: 'https://serveur.invalid'] + $data);
    (new SyncConnection($c->id))->handle();
    expect($c->refresh()->status)->toBe('error')->and($c->last_error)->toContain($status === 400 ? '[masqué]' : 'indisponible');
    $visible = json_encode([DB::table('connections')->get(), DB::table('audit_logs')->get()]).as_user($this->user)->get('/connexions')->assertOk()->getContent();
    foreach ($secrets as $secret) {
        expect($visible)->not->toContain($secret);
    }
})->with($all)->with([400, 500]);

it('signale une page web reçue à la place de l’API', function (string $provider) {
    Http::fake(['*' => Http::response('<!doctype html><title>Connexion</title>', 200, ['Content-Type' => 'text/html; charset=utf-8'])]);
    $c = $this->ws->connections()->create(['name' => 'Perso', 'status' => 'unknown', 'base_url' => Connectors::MAP[$provider]::BASE ?: 'https://serveur.invalid'] + Simulator::connection($provider));
    (new SyncConnection($c->id))->handle();
    expect($c->refresh()->status)->toBe('error')->and($c->last_error)->not->toBeEmpty();
})->with($all);

it('traite un délai dépassé comme un résultat inconnu', function (string $provider) {
    $c = connect($this->ws, $provider);
    Simulator::fail('#\.sim\.test#', 'timeout', 50);
    try {
        Connectors::for($c)->test();
        $this->fail('Le délai dépassé a été ignoré.');
    } catch (ApiException $e) {
        expect($e->kind)->toBe('timeout')->and($e->transient())->toBeTrue();
    }
})->with($all);

it('renvoie des fiches de domaine normalisées', function (string $provider) {
    $registrar = registered_at($provider, 'fiche.test');
    $keys = ['auto_renew', 'expires_at', 'fqdn', 'nameservers', 'privacy'];
    foreach ([$registrar->domain('fiche.test'), collect($registrar->domains())->firstWhere('fqdn', 'fiche.test')] as $d) {
        expect(collect($d)->keys()->sort()->values()->all())->toBe($keys)->and($d['expires_at'])->not->toBeNull()->and($d['nameservers'])->toBeArray();
    }
    expect(array_column($registrar->inventory()['domains'], 'fqdn'))->toContain('fiche.test');
    expect($registrar->domain('absent.test'))->toBeNull()->and($registrar->orderStatus('absent.test'))->toBe('absent')->and($registrar->orderStatus('fiche.test'))->toBe('registered');
})->with($registrars);

it('donne un prix ou dit qu’il est inconnu', function (string $provider) {
    $registrar = registered_at($provider, 'pris.test');
    foreach (['libre.test' => true, 'pris.test' => false] as $fqdn => $available) {
        $offer = $registrar->check($fqdn);
        expect($offer)->toHaveKeys(['available', 'premium', 'currency', 'first_year', 'renewal', 'privacy_price', 'taxes_included', 'note'])->and($offer['available'])->toBe($available);
        foreach (['first_year', 'renewal', 'privacy_price'] as $price) {
            // Zéro se dit « offert » : un prix absent doit rester null.
            expect($offer[$price] === null || is_numeric($offer[$price]))->toBeTrue();
        }
        expect($offer['renewal'] === null || $offer['renewal'] > 0)->toBeTrue('Un renouvellement inconnu vaut null, jamais zéro.');
    }
    expect($registrar->check('libre.test')['first_year'])->toBeGreaterThan(0);
})->with($registrars);

it('n’envoie qu’une commande, même si la réponse se perd', function (string $provider, int|string|null $failure) {
    $c = connect($this->ws, $provider);
    $pattern = Simulator::double($provider)::ORDER;
    expect($pattern)->not->toBe('');
    $offer = as_user($this->user)->postJson('/domaines/devis', ['fqdn' => 'achat.test', 'buy' => true])->assertOk()->json('offers.0');
    if ($failure) {
        Simulator::fail($pattern, $failure);
    }
    $op = launch($this->user, config_for('achat.test', ['mode' => 'buy', 'registrar_id' => $c->id, 'quote_id' => $offer['quote_id'], 'profile' => 'reserved']));
    expect($op->status)->toBe($failure ? 'waiting' : 'succeeded')->and(step($op, 'purchase')->submitted_at)->not->toBeNull();
    // Jamais arrivée : elle reste incertaine, puis demande une vérification, sans être renvoyée.
    expect(advance($op, 3)->status)->toBe(in_array($failure, ['timeout', 500], true) ? 'action_required' : 'succeeded')->and(Simulator::log($pattern))->toHaveCount(1);
})->with($registrars)->with(['réponse reçue' => null, 'réponse perdue' => 'lost', 'demande jamais traitée' => 'timeout', 'erreur du serveur' => 500]);

it('ne dit pas une commande partie quand seule sa préparation a échoué', function (string $provider) {
    $registrar = Connectors::registrar(connect($this->ws, $provider));
    $offer = $registrar->check('prepa.test');
    $pattern = Simulator::double($provider)::ORDER;
    // Tout échoue sauf la commande elle-même : un contrôle préalable doit le signaler par « sent: false ».
    Simulator::fail(str_replace('#^', '#^(?!', substr($pattern, 0, -1)).')#', 'timeout');
    try {
        $registrar->order('prepa.test', $offer, true);
        expect(Simulator::log($pattern))->toHaveCount(1);
    } catch (ApiException $e) {
        expect($e->sent)->toBeFalse()->and($e->transient())->toBeTrue()->and(Simulator::log($pattern))->toBe([]);
    }
})->with($registrars);

it('change les serveurs de noms', function (string $provider) {
    $registrar = registered_at($provider, 'ns.test');
    $registrar->setNameservers('ns.test', ['ada.ns.cloudflare.com', 'ben.ns.cloudflare.com']);
    expect($registrar->domain('ns.test')['nameservers'])->toBe(['ada.ns.cloudflare.com', 'ben.ns.cloudflare.com']);
})->with($registrars);

it('publie un DS, ou annonce clairement que c’est impossible', function (string $provider) {
    $registrar = registered_at($provider, 'ds.test');
    $can = $this->ws->connection($provider)->can('dnssec');
    try {
        $registrar->addDs('ds.test', ['algorithm' => 13, 'public_key' => 'cle-publique', 'flags' => 257]);
        expect($can)->toBeTrue()->and(array_column($registrar->dsRecords('ds.test'), 'public_key'))->toContain('cle-publique');
    } catch (ApiException $e) {
        expect($e->kind)->toBe('unsupported')->and($can)->toBeFalse();
    }
})->with($registrars);

it('lit et écrit une zone sans toucher aux autres valeurs', function (string $provider) {
    $api = Connectors::dns(connect($this->ws, $provider));
    expect($api->findZone('zone.test'))->toBeNull();
    Simulator::set(Simulator::double($provider)::emptyZone('zone.test'));
    $id = $api->findZone('zone.test')['id'];
    $keys = function () use ($api, $id): array {
        $out = array_map(fn (Record $r) => $r->key(), $api->records($id, 'zone.test'));
        sort($out);

        return $out;
    };
    $find = fn (Record $wanted): Record => collect($api->records($id, 'zone.test'))->firstOrFail(fn (Record $r) => $r->key() === $wanted->key());
    $make = fn (string $type, string $name, string $content, ?int $priority = null) => Record::make(['type' => $type, 'name' => $name, 'content' => $content, 'ttl' => 3600, 'priority' => $priority]);
    $records = [
        $make('A', '@', '192.0.2.1'), $make('A', '@', '192.0.2.2'), $make('AAAA', 'six', '2001:db8::1'), $make('CNAME', 'www', 'zone.test'),
        $make('MX', '@', 'mx1.zone.test', 10), $make('MX', '@', 'mx2.zone.test', 20), $make('SRV', '_sip._tcp', '5 5060 sip.zone.test', 10),
        $make('TXT', '@', 'v=spf1 -all'), $make('TXT', '@', str_repeat('longue valeur ', 25).'fin'), $make('CAA', '@', '0 issue "letsencrypt.org"'),
    ];
    $expected = fn (array $list) => collect($list)->map(fn (Record $r) => $r->key())->sort()->values()->all();
    foreach ($records as $r) {
        $api->applyChange($id, 'zone.test', change('create', null, $r));
    }
    expect($keys())->toBe($expected($records));

    foreach ([[0, $make('A', '@', '192.0.2.9')], [4, $make('MX', '@', 'mx9.zone.test', 5)], [8, $make('TXT', '@', 'courte')]] as [$i, $after]) {
        $api->applyChange($id, 'zone.test', change('update', $find($records[$i]), $after));
        $records[$i] = $after;
        expect($keys())->toBe($expected($records));
    }
    foreach ([1, 5, 7, 3] as $i) {
        $api->applyChange($id, 'zone.test', change('delete', $find($records[$i]), null));
        unset($records[$i]);
        expect($keys())->toBe($expected($records));
    }
})->with($dns);

it('annonce l’entrée telle que le fournisseur la garde', function (string $provider, array $row) {
    $api = Connectors::dns(connect($this->ws, $provider));
    Simulator::set(Simulator::double($provider)::emptyZone('zone.test'));
    $id = $api->findZone('zone.test')['id'];
    $r = Record::make($row + ['type' => 'A', 'name' => 'ttl', 'content' => '192.0.2.1']);
    $api->applyChange($id, 'zone.test', change('create', null, $r));
    // Sans cela, une reprise après réponse perdue prendrait sa propre écriture pour une dérive.
    expect(ZoneDiff::hash($api->records($id, 'zone.test')))->toBe(ZoneDiff::hash([$api->stored($r)]));
    expect($api->stored($api->stored($r)))->toEqual($api->stored($r))->and($api->stored($r)->key())->toBe($r->key());
})->with($dns)->with([
    'automatique' => [['ttl' => 1]], 'plus court accepté' => [['ttl' => 60]], 'ordinaire' => [['ttl' => 7200]], 'plus long accepté' => [['ttl' => 2592000]],
    'proxy' => [['ttl' => 3600, 'proxied' => true]], 'commentaire' => [['ttl' => 3600, 'comment' => 'note']],
]);

it('remonte une panne au lieu de la prendre pour une absence ou un succès', function (string $provider, int|string $how, string $kind) {
    $c = connect($this->ws, $provider);
    $api = Connectors::for($c);
    $record = Record::make(['type' => 'A', 'name' => '@', 'content' => '192.0.2.1', 'ttl' => 3600]);
    $calls = [];
    if ($api instanceof Registrar) {
        $api->order('panne.test', $api->check('panne.test'), true);
        $calls += ['domains' => fn () => $api->domains(), 'domain' => fn () => $api->domain('panne.test'), 'check' => fn () => $api->check('panne.test'), 'orderStatus' => fn () => $api->orderStatus('panne.test'),
            'setNameservers' => fn () => $api->setNameservers('panne.test', ['a.ns.test', 'b.ns.test']), 'inventory' => fn () => $api->inventory()];
    }
    if ($api instanceof DnsProvider) {
        Simulator::set(Simulator::double($provider)::emptyZone('panne.test'));
        $id = $api->findZone('panne.test')['id'];
        $calls += ['findZone' => fn () => $api->findZone('panne.test'), 'records' => fn () => $api->records($id, 'panne.test'), 'applyChange' => fn () => $api->applyChange($id, 'panne.test', change('create', null, $record))];
    }
    if ($api instanceof Platform) {
        ['state' => $state, 'type' => $type, 'id' => $service] = Simulator::double($provider)::emptyService();
        Simulator::set($state);
        $calls += ['inventory' => fn () => $api->inventory(), 'routes' => fn () => $api->domains($type, $service), 'attach' => fn () => $api->attach($type, $service, platform_route('panne.test'), null),
            'redeploy' => fn () => $api->redeploy($type, $service), 'service' => fn () => $api->service($type, $service), 'saveEnvironment' => fn () => $api->saveEnvironment($type, ['env' => ''] + ($type === 'compose' ? ['composeId' => $service] : ['applicationId' => $service]) + ['id' => $service], 'A=1', ['A' => '1'])];
    }
    foreach ($calls as $name => $call) {
        $state = Simulator::state();
        $before = count($state['log']);
        Simulator::fail('#\.sim\.test#', $how, 100);
        try {
            $call();
            $this->fail("{$name}() a ignoré la panne.");
        } catch (ApiException $e) {
            expect($e->kind)->toBe($kind, $name);
        }
        $writes = array_filter(array_slice(Simulator::log('##'), $before), fn ($l) => ! str_starts_with($l, 'GET'));
        expect(count($writes))->toBeLessThanOrEqual(1, "{$name}() renvoie une écriture au résultat inconnu.");
        Simulator::set(['failures' => []]);
    }
})->with(array_values(array_unique([...$registrars, ...$dns, ...$platforms])))->with(['panne' => [503, 'server'], 'refus' => [403, 'forbidden'], 'délai' => ['timeout', 'timeout']]);

/** @return array<string, mixed> */
function platform_route(string $host): array
{
    return ['host' => $host, 'path' => '/', 'port' => 3000, 'https' => true, 'certificateType' => 'letsencrypt', 'serviceName' => null];
}

it('pose et retire une route sans toucher aux voisines', function (string $provider) {
    ['state' => $state, 'type' => $type, 'id' => $id] = Simulator::double($provider)::emptyService();
    expect($id)->not->toBe('', 'emptyService() absent du double.');
    Simulator::set($state);
    $api = Connectors::platform(connect($this->ws, $provider));
    $hosts = fn () => collect($api->domains($type, $id))->pluck('host')->sort()->values()->all();
    expect($hosts())->toBe([])->and($api->inventory())->toHaveKeys(['servers', 'services']);
    $api->attach($type, $id, platform_route('un.test'), null);
    $api->attach($type, $id, platform_route('deux.test'), null);
    expect($hosts())->toBe(['deux.test', 'un.test']);
    $api->detach($type, $id, collect($api->domains($type, $id))->firstWhere('host', 'un.test')['domainId']);
    expect($hosts())->toBe(['deux.test']);
    $api->redeploy($type, $id);
    expect($api->deployments($type, $id) === null || count($api->deployments($type, $id)) === 1)->toBeTrue();
    $api->saveEnvironment($type, $api->service($type, $id), 'CLE=valeur', ['CLE' => 'valeur']);
    expect($api->service($type, $id)['env'])->toContain('CLE=valeur');
})->with($platforms);

it('garde les doubles hors du code réel', function () {
    // Balayage de texte : arch() analyse tout le code et dépasse la mémoire de PHP avec la suite complète.
    $users = [];
    foreach (File::allFiles(app_path()) as $file) {
        $path = $file->getRelativePathname();
        if (! str_starts_with($path, 'Infrastructure/Demo/') && ! str_ends_with($path, 'Demo.php') && preg_match('/Infrastructure\\\\Demo\b|\b\w+Demo::/', $file->getContents())) {
            $users[] = $path;
        }
    }
    expect($users)->toBe(['Providers/DemoServiceProvider.php']);
});
