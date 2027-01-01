<?php

namespace App\Application;

use App\Application\Dns\ZoneService;
use App\Application\Notifications\Notifier;
use App\Domain\Fqdn;
use App\Domain\Fr;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\DnsProvider;
use App\Infrastructure\Connectors\Platform;
use App\Infrastructure\Connectors\Registrar;
use App\Jobs\CheckDomain;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Rapproche registrars, zones et routes des serveurs à partir des inventaires déjà lus.
 * N'écrit que des fiches locales : rien n'est modifié ni supprimé chez un fournisseur.
 */
final class Discovery
{
    /** Adresses techniques partagées, sans domaine à gérer. */
    private const SHARED = '/(^|\.)(sslip\.io|nip\.io|traefik\.me)$/';

    /** Noms d'usage technique dans une zone : ils répondent rarement à un navigateur. */
    private const TECHNICAL = '/^(mail|smtp|imap|pop3?|mx|ns|ftp|sftp|autodiscover|autoconfig|cpanel|webdisk|whm|lyncdiscover|sip|enterprise(registration|enrollment)|bounces?|dkim)\d*$/';

    public function __construct(private readonly ZoneService $zones) {}

    /** @return list<array{fqdn: string, unicode: string, sources: list<string>, routes: int, cloudflare: ?string, ignored: bool}> domaines trouvés mais pas encore suivis */
    public function candidates(Workspace $ws): array
    {
        $connections = $this->connections($ws);
        $known = $ws->domains()->pluck('fqdn')->all();
        $ignored = (array) $ws->setting('ignored', []);
        $found = [];
        $add = function (string $raw, string $source) use (&$found, $known, $ignored): void {
            $name = Fqdn::tryParse($raw);
            if ($name && ! in_array($name->ascii, $known, true)) {
                $found[$name->ascii] ??= ['fqdn' => $name->ascii, 'unicode' => $name->unicode, 'sources' => [], 'routes' => 0, 'cloudflare' => null, 'ignored' => in_array($name->ascii, $ignored, true)];
                $found[$name->ascii]['sources'] = array_values(array_unique([...$found[$name->ascii]['sources'], $source]));
            }
        };
        foreach ($connections->whereIn('provider', Connectors::with(Registrar::class, DnsProvider::class)) as $c) {
            foreach (data_get($c->inventory, 'domains', []) as $d) {
                $add((string) $d['fqdn'], $c->name);
                $key = strtolower((string) $d['fqdn']);
                if ($c->provider === 'cloudflare' && isset($found[$key])) {
                    $found[$key]['cloudflare'] = $d['status'] === 'active' ? 'active' : 'pending';
                }
            }
        }
        foreach ($this->routes($connections) as $r) {
            if (in_array($r['host'], $ignored, true)) {
                continue;
            }
            $owner = self::owner($r['host'], [...$known, ...array_map(strval(...), array_keys($found))]);
            if ($owner === null) {
                $add($owner = self::apex($r['host']), $connections->firstWhere('id', $r['connection_id'])->name);
            }
            if (isset($found[$owner])) {
                $found[$owner]['routes']++;
            }
        }
        ksort($found);

        return array_values($found);
    }

    /** @param list<string> $names @return int nombre de fiches créées */
    public function import(Workspace $ws, array $names, ?int $projectId = null): int
    {
        return $this->locked($ws, fn () => $this->create($ws, $names, $projectId));
    }

    /** Synchronisation automatique, juste après la lecture réussie d'une connexion. */
    public function after(Connection $c): void
    {
        $ws = $c->workspace;
        if (! $ws->setting('auto_sync')) {
            return;
        }
        $this->locked($ws, function () use ($ws, $c): void {
            $ws->refresh(); // réglages peut-être changés pendant l'attente du verrou
            if ($count = $this->create($ws, array_column(array_filter($this->candidates($ws), fn ($d) => ! $d['ignored']), 'fqdn'))) {
                app(Notifier::class)->bell($ws, null, 'sync', 'Nouveaux domaines reliés', Fr::count($count, 'domaine', 'ajouté').' depuis '.$c->name.'.', "sync:{$c->id}:".now()->getTimestamp(), '/domaines');
            }
            // Seul l'inventaire qui vient d'être lu est rapproché : un autre, plus ancien, pourrait rétablir un état dépassé.
            $names = $ws->domains()->pluck('fqdn')->all();
            $routes = $this->routes(new Collection([$c]));
            foreach ($ws->domains()->whereNull('archived_at')->with(['zone.connection', 'registrar', 'hosts.connection'])->get() as $domain) {
                $domain->setRelation('workspace', $ws);
                if ($domain->operations()->whereNotIn('status', ['draft', 'succeeded', 'cancelled'])->exists()) {
                    continue;
                }
                if ($changes = $this->link($domain, new Collection([$c]), $names, $routes)) {
                    Audit::log($domain, 'domain.linked', "{$domain->unicode} relié : ".implode(', ', $changes));
                    CheckDomain::dispatch($domain->id);
                }
            }
        });
    }

    /** Ces noms ne reviennent plus par la synchronisation automatique. @param list<string> $names */
    public static function ignore(Workspace $ws, array $names): void
    {
        $ws->update(['settings' => ['ignored' => array_values(array_unique([...(array) $ws->setting('ignored', []), ...$names]))] + ($ws->settings ?? [])]);
    }

    /**
     * Sites de ce domaine connus d'une plateforme ou de la zone, mais pas suivis.
     * La zone ne dit pas si un site répond : ses noms sont proposés, jamais ajoutés d'office.
     *
     * @return list<array{name: string, fqdn: string, source: string, origin: string, suggested: bool}>
     */
    public function untracked(Domain $domain): array
    {
        $ws = $domain->workspace;
        $names = $ws->domains()->pluck('fqdn')->all();
        $ignored = (array) $ws->setting('ignored', []);
        $connections = $this->connections($ws);
        $tracked = $domain->hosts()->where('target', '!=', 'none')->pluck('name')->all();
        $out = [];
        $add = function (string $label, string $source, string $origin) use (&$out, $domain, $names, $ignored, $tracked): void {
            $fqdn = $label === '@' ? $domain->fqdn : "{$label}.{$domain->fqdn}";
            if (! isset($out[$label]) && ! in_array($label, $tracked, true) && Fqdn::tryParse($fqdn) && self::owner($fqdn, $names) === $domain->fqdn) {
                $out[$label] = ['name' => $label, 'fqdn' => Fqdn::show($fqdn), 'source' => $source, 'origin' => $origin, 'suggested' => $source === 'route' && ! in_array($fqdn, $ignored, true)];
            }
        };
        foreach ($this->routes($connections) as $r) {
            if (self::owner($r['host'], $names) === $domain->fqdn) {
                $add(self::name($r['host'], $domain), 'route', $r['service']['name'].' · '.$connections->firstWhere('id', $r['connection_id'])->name);
            }
        }
        $records = $domain->zone?->records()->get() ?? new Collection;
        $mail = [...$domain->mailDomains()->pluck('fqdn')->all(), ...$records->whereIn('type', ['MX', 'NS'])->flatMap(fn ($r) => [$r->content, ...($r->name === '@' ? [] : ["{$r->name}.{$domain->fqdn}"])])->all()];
        foreach ($records->whereIn('type', ['A', 'AAAA', 'CNAME'])->sortBy('name') as $r) {
            $fqdn = $r->name === '@' ? $domain->fqdn : "{$r->name}.{$domain->fqdn}";
            // Une adresse privée n'est pas joignable d'ici ; « _ » et « * » ne désignent pas un site.
            $private = $r->type !== 'CNAME' && ! filter_var($r->content, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($private || preg_match('/[_*]/', $r->name.($r->type === 'CNAME' ? $r->content : '')) || preg_match(self::TECHNICAL, explode('.', $r->name)[0]) || ($r->name !== '@' && in_array($fqdn, $mail, true))) {
                continue;
            }
            $add($r->name, 'dns', "{$r->type} {$r->content}");
        }

        return array_values($out);
    }

    /**
     * Suit et surveille les sites demandés, y compris ceux retirés ou éteints auparavant. Rien n'est écrit à distance.
     *
     * @param  list<string>  $labels
     */
    public function track(Domain $domain, array $labels): int
    {
        $ws = $domain->workspace;

        return $this->locked($ws, function () use ($ws, $domain, $labels): int {
            $ws->refresh();
            $found = collect($this->untracked($domain))->whereIn('name', $labels);
            $hosts = $found->map(fn ($f) => $f['name'] === '@' ? $domain->fqdn : "{$f['name']}.{$domain->fqdn}")->all();
            $ws->update(['settings' => ['ignored' => array_values(array_diff((array) $ws->setting('ignored', []), $hosts))] + ($ws->settings ?? [])]);
            $domain->setRelation('workspace', $ws);
            $domain->update(['services' => ['monitoring' => true] + ($domain->services ?? [])]);
            $this->linkRoutes($domain, $ws->domains()->pluck('fqdn')->all(), array_values(array_filter($this->routes($this->connections($ws)), fn ($r) => in_array($r['host'], $hosts, true))));
            foreach ($found->where('source', 'dns') as $f) {
                $preview = (bool) ($domain->services['preview'] ?? true) && $f['name'] !== 'www';
                $domain->hosts()->updateOrCreate(['name' => $f['name']], ['target' => 'external', 'address' => explode(' ', $f['origin'], 2)[1], 'preview_enabled' => $preview, 'next_preview_at' => $preview ? now() : null]);
            }
            $count = $domain->hosts()->whereIn('name', $labels)->where('target', '!=', 'none')
                ->where(fn ($q) => $q->where('monitor_enabled', false)->orWhereIn('name', $found->pluck('name')))->update(['monitor_enabled' => true, 'next_check_at' => now()]);
            if ($count > 0) {
                if ($domain->state === 'reserved') {
                    $domain->update(['state' => 'active']);
                }
                Audit::log($domain, 'host.tracked', Fr::count($count, 'site', 'suivi').' et surveillé'.($count > 1 ? 's' : '').' : '.implode(', ', $labels));
            }

            return $count;
        });
    }

    private static function name(string $host, Domain $domain): string
    {
        return $host === $domain->fqdn ? '@' : substr($host, 0, -strlen($domain->fqdn) - 1);
    }

    private function locked(Workspace $ws, callable $run): mixed
    {
        return Cache::lock("discovery:{$ws->id}", 120)->block(50, $run);
    }

    /** @param list<string> $names */
    private function create(Workspace $ws, array $names, ?int $projectId = null): int
    {
        $connections = $this->connections($ws);
        $routes = $this->routes($connections);
        $count = 0;
        foreach ($names as $raw) {
            $name = Fqdn::tryParse($raw);
            if (! $name || $ws->domains()->where('fqdn', $name->ascii)->exists()) {
                continue;
            }
            // Un import demandé annule un retrait précédent, sous-domaines compris.
            $ignored = (array) $ws->setting('ignored', []);
            $kept = array_values(array_filter($ignored, fn ($i) => self::owner($i, [$name->ascii]) === null));
            if ($kept !== $ignored) {
                $ws->update(['settings' => ['ignored' => $kept] + $ws->settings]);
            }
            $domain = DB::transaction(function () use ($ws, $name, $projectId, $connections, $routes): Domain {
                $domain = $ws->domains()->create(['fqdn' => $name->ascii, 'unicode' => $name->unicode, 'project_id' => $projectId, 'state' => 'reserved', 'services' => ['cloudflare' => false, 'alerts' => true]]);
                $this->link($domain, $connections, $ws->domains()->pluck('fqdn')->all(), $routes);
                Audit::log($domain, 'domain.imported', "{$name->unicode} importé");

                return $domain;
            });
            // Zone et échéance lues en arrière-plan, espacées pour respecter les quotas.
            CheckDomain::dispatch($domain->id)->delay($count * 3);
            $count++;
        }

        return $count;
    }

    /**
     * @param  Collection<int, Connection>  $connections
     * @param  list<string>  $names  domaines suivis dans l'espace
     * @param  list<array{host: string, target: string, connection_id: int, service: array<string, mixed>, domain: array<string, mixed>, ip: ?string}>  $routes
     * @return list<string> ce qui a changé
     */
    private function link(Domain $domain, Collection $connections, array $names, array $routes): array
    {
        $changes = [];
        $entry = fn (?Connection $c) => $c ? collect(data_get($c->inventory, 'domains', []))->first(fn ($d) => strtolower($d['fqdn']) === $domain->fqdn) : null;

        $registrar = $connections->first(fn (Connection $c) => in_array($c->provider, Connectors::with(Registrar::class), true) && $entry($c));
        // Une connexion retirée ne retient plus rien : la nouvelle prend sa place.
        if ($registrar && ($domain->registrar_id === null || self::gone($domain->registrar))) {
            $info = $entry($registrar);
            $domain->update(['registrar_id' => $registrar->id, 'nameservers' => $info['nameservers'] ?? null, 'privacy' => $info['privacy'] ?? null, 'auto_renew' => $info['auto_renew'] ?? null, 'expires_at' => $info['expires_at'] ?? null]);
            $changes[] = "registrar {$registrar->name}";
        }

        $cloudflare = $connections->first(fn (Connection $c) => $c->provider === 'cloudflare' && $entry($c));
        if ($cloudflare && $this->linkCloudflare($domain, $cloudflare, $entry($cloudflare))) {
            $changes[] = "zone {$cloudflare->name}";
        } elseif (! $cloudflare && $registrar && (! $domain->zone || self::gone($domain->zone->connection)) && $registrar->can('dns') && self::delegated($registrar->provider, (array) $domain->nameservers)
            && $remote = rescue(fn () => Connectors::dns($registrar)->findZone($domain->fqdn), null, false)) {
            if ($domain->zone) {
                $this->zones->snapshot($domain->zone, "Avant passage à {$registrar->name}");
            }
            $domain->zone()->updateOrCreate([], ['connection_id' => $registrar->id, 'remote_id' => $remote['id'], 'status' => 'active', 'complete' => true, 'hash' => null]);
            $domain->unsetRelation('zone');
            $domain->update(['dns_id' => $registrar->id]);
            $changes[] = "zone {$registrar->name}";
        }

        return [...$changes, ...$this->linkMail($domain, $connections, $names), ...$this->linkRoutes($domain, $names, $routes)];
    }

    private static function gone(?Connection $c): bool
    {
        return $c?->status === 'disconnected';
    }

    /** Domaines déjà présents chez Resend : associés en lecture. Ni clé, ni entrée DNS, ni expéditeur n'est créé. @param Collection<int, Connection> $connections @param list<string> $names @return list<string> */
    private function linkMail(Domain $domain, Collection $connections, array $names): array
    {
        $changes = [];
        // Le nom le plus court d'abord : les écrans qui n'en montrent qu'un prennent le domaine lui-même.
        foreach ($connections->where('provider', 'resend')->flatMap(fn (Connection $c) => (array) data_get($c->inventory, 'domains', []))->sortBy(fn ($d) => strlen($d['fqdn'])) as $d) {
            if (self::owner($d['fqdn'], $names) !== $domain->fqdn) {
                continue;
            }
            $mail = $domain->mailDomains()->updateOrCreate(['fqdn' => $d['fqdn']], ['remote_id' => $d['id'], 'status' => $d['status'], 'checked_at' => now()]);
            if ($mail->wasRecentlyCreated) {
                $changes[] = "envoi {$d['fqdn']}";
            }
        }

        return $changes;
    }

    /** @param array<string, mixed> $z */
    private function linkCloudflare(Domain $domain, Connection $c, array $z): bool
    {
        $active = $z['status'] === 'active';
        $zone = $domain->zone;
        // Une zone en attente ne remplace pas celle qui répond ; une zone active n'est jamais rétrogradée ici.
        $lost = $zone && self::gone($zone->connection) && ($active || $zone->remote_id === $z['id']);
        if ($zone && ! $lost && ($zone->connection?->provider === 'cloudflare' ? $zone->remote_id !== $z['id'] || $zone->status === 'active' || ! $active : ! $active)) {
            return false;
        }
        if ($zone && $zone->remote_id !== $z['id']) {
            $this->zones->snapshot($zone, "Avant passage à {$c->name}");
        }
        $domain->zone()->updateOrCreate([], ['connection_id' => $c->id, 'remote_id' => $z['id'], 'status' => $active ? 'active' : 'pending', 'complete' => $active, 'hash' => null]);
        $domain->unsetRelation('zone');
        $domain->update(['dns_id' => $c->id, 'services' => ['cloudflare' => true] + ($domain->services ?? [])]);
        $domain->setService('cloudflare', $active ? 'active' : 'pending', null, ['nameservers' => $z['nameservers'] ?? []]);

        return true;
    }

    /** @param list<string> $names @param list<array{host: string, target: string, connection_id: int, service: array<string, mixed>, domain: array<string, mixed>, ip: ?string}> $routes @return list<string> */
    private function linkRoutes(Domain $domain, array $names, array $routes): array
    {
        $changes = [];
        $ignored = (array) $domain->workspace->setting('ignored', []);
        foreach ($routes as $r) {
            if (self::owner($r['host'], $names) !== $domain->fqdn || in_array($r['host'], $ignored, true)) {
                continue;
            }
            $label = self::name($r['host'], $domain);
            $host = $domain->hosts()->firstOrNew(['name' => $label]);
            // Une destination choisie ailleurs n'est pas remplacée. Un second chemin sur le même nom garde la première route.
            if ($host->exists && $host->target !== 'none' && ! self::gone($host->connection) && ($host->connection_id !== $r['connection_id'] || $host->remote_id !== $r['domain']['id'])) {
                continue;
            }
            // Un site relié pour la première fois est capturé, sauf si les aperçus ont été refusés pour ce domaine. « www » double la racine.
            $double = $label === 'www' && in_array($domain->fqdn, array_column($routes, 'host'), true);
            if ((! $host->exists || $host->target === 'none') && ! $double && ($domain->services['preview'] ?? true)) {
                $host->fill(['preview_enabled' => true, 'next_preview_at' => now()]);
                $domain->update(['services' => ['preview' => true] + ($domain->services ?? [])]);
            }
            // La surveillance est toujours allumée à la première liaison, sauf refus explicite pour ce domaine.
            if ((! $host->exists || $host->target === 'none') && ($domain->services['monitoring'] ?? true)) {
                $host->fill(['monitor_enabled' => true, 'next_check_at' => now()]);
                $domain->update(['services' => ['monitoring' => true] + ($domain->services ?? [])]);
            }
            $host->fill(['target' => $r['target'], 'connection_id' => $r['connection_id'], 'service_type' => $r['service']['type'], 'service_id' => $r['service']['id'], 'service_label' => $r['service']['name'], 'compose_service' => $r['domain']['service'] ?? null, 'port' => array_key_exists('port', $r['domain']) ? $r['domain']['port'] : ($host->service_id === $r['service']['id'] ? $host->port : null), 'path' => $r['domain']['path'] ?? '/', 'certificate' => $r['domain']['certificate'] ?? 'none', 'address' => $r['ip'], 'remote_id' => $r['domain']['id']]);
            if ($host->isDirty()) {
                $host->save();
                $changes[] = "route {$r['host']}";
            }
        }
        if ($changes !== [] && $domain->state === 'reserved') {
            $domain->update(['state' => 'active']);
        }

        return $changes;
    }

    /** @return Collection<int, Connection> */
    private function connections(Workspace $ws): Collection
    {
        return $ws->connections()->whereIn('provider', Connectors::with(Registrar::class, DnsProvider::class, Platform::class))->where('status', '!=', 'disconnected')->orderBy('id')->get()->toBase();
    }

    /** @param Collection<int, Connection> $connections @return list<array{host: string, target: string, connection_id: int, service: array<string, mixed>, domain: array<string, mixed>, ip: ?string}> chemin racine en premier */
    private function routes(Collection $connections): array
    {
        $out = [];
        foreach ($connections->whereIn('provider', Connectors::with(Platform::class)) as $c) {
            $servers = collect(data_get($c->inventory, 'servers', []));
            foreach (data_get($c->inventory, 'services', []) as $s) {
                foreach ($s['domains'] ?? [] as $d) {
                    $host = Fqdn::tryParse((string) $d['host']);
                    if ($host && ! preg_match(self::SHARED, $host->ascii)) {
                        $out[] = ['host' => $host->ascii, 'target' => $c->provider, 'connection_id' => $c->id, 'service' => $s, 'domain' => $d, 'ip' => $servers->firstWhere('id', $s['server_id'])['ip'] ?? null];
                    }
                }
            }
        }
        usort($out, fn ($a, $b) => strlen($a['domain']['path'] ?? '/') <=> strlen($b['domain']['path'] ?? '/'));

        return $out;
    }

    /** Domaine le plus précis qui contient cet hôte. @param list<string> $names */
    private static function owner(string $host, array $names): ?string
    {
        $match = array_filter($names, fn (string $n) => $host === $n || str_ends_with($host, '.'.$n));
        usort($match, fn ($a, $b) => strlen($b) <=> strlen($a));

        return $match[0] ?? null;
    }

    /** ponytail: suffixes composés courants seulement ; passer à la Public Suffix List si une autre extension se présente. */
    private static function apex(string $host): string
    {
        return implode('.', array_slice(explode('.', $host), preg_match('/\.(co|com|org|net|gov|ac|asso|gouv)\.[a-z]{2}$/', $host) ? -3 : -2));
    }

    /**
     * Relie la zone qui répond vraiment, même si le domaine est acheté ailleurs, et détache celle qui ne sert plus.
     * Fiche locale seulement : la zone distante reste intacte.
     */
    public function followDelegation(Domain $domain): void
    {
        $public = (array) $domain->nameservers;
        if ($public === [] || $domain->operations()->whereNotIn('status', ['draft', 'succeeded', 'cancelled'])->exists()) {
            return;
        }
        $zone = $domain->zone()->with('connection')->first();
        $provider = $zone?->getRelationValue('connection')?->provider;
        if ($zone && self::nameservers((string) $provider) !== null && ! self::delegated($provider, $public)) {
            $name = $zone->getRelationValue('connection')->name;
            $this->zones->snapshot($zone, "Avant détachement de {$name}");
            $zone->records()->delete();
            $zone->update(['connection_id' => null, 'remote_id' => null, 'status' => 'local', 'hash' => null, 'synced_at' => null]);
            $domain->update(['dns_id' => null]);
            Audit::log($domain, 'domain.linked', "Zone {$name} détachée : {$domain->unicode} est délégué à ".implode(', ', $public), level: 'warning');
        }
        if ($zone && ($zone->connection_id !== null || $zone->records()->exists())) {
            return;
        }
        foreach ($this->connections($domain->workspace)->whereIn('provider', Connectors::with(DnsProvider::class)) as $c) {
            if ($c->can('dns') && self::delegated($c->provider, $public) && $found = Connectors::dns($c)->findZone($domain->fqdn)) {
                $domain->zone()->updateOrCreate([], ['connection_id' => $c->id, 'remote_id' => $found['id'], 'status' => 'active', 'complete' => true, 'hash' => null]);
                $domain->update(['dns_id' => $c->id]);
                Audit::log($domain, 'domain.linked', "{$domain->unicode} relié : zone {$c->name}");

                return;
            }
        }
    }

    /** La zone d'un registrar ne fait foi que si ses serveurs de noms sont en service. @param list<string> $nameservers */
    public static function delegated(string $provider, array $nameservers): bool
    {
        $pattern = self::nameservers($provider);

        return $pattern !== null && preg_grep($pattern, $nameservers) !== [];
    }

    /** @return ?non-empty-string */
    private static function nameservers(string $provider): ?string
    {
        return isset(Connectors::MAP[$provider]) ? Connectors::MAP[$provider]::NAMESERVERS : null;
    }
}
