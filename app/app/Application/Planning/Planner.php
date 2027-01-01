<?php

namespace App\Application\Planning;

use App\Domain\Dns\Record;
use App\Domain\Fqdn;
use App\Domain\Fr;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Platform;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\Host;
use App\Models\Quote;
use App\Models\Workspace;

/** Transforme un choix de configuration en étapes. Lecture seule : aucun appel d'écriture, aucune ligne créée. */
final class Planner
{
    /** @param array<string, mixed> $c configuration validée par ConfigurationRequest */
    public function plan(Workspace $ws, string $fqdn, array $c, ?Domain $domain = null): Plan
    {
        $plan = new Plan;
        $buy = ($c['mode'] ?? 'connect') === 'buy' && $domain === null;
        $services = $c['services'] ?? [];
        $cloudflare = $this->connection($ws, 'cloudflare');
        $wantsCloudflare = (bool) ($services['cloudflare'] ?? false);
        $registrar = isset($c['registrar_id']) ? $ws->connections()->find($c['registrar_id']) : null;

        if ($buy) {
            $this->purchase($plan, $ws, $fqdn, $c, $registrar);
        }
        $hosts = $this->hosts($plan, $ws, $fqdn, $c['hosts'] ?? [], $domain);

        if ($wantsCloudflare) {
            if (! $cloudflare) {
                $plan->block('Connecte Cloudflare avant de lui confier la zone, ou choisis un DNS externe.');
            } elseif (! $domain || $domain->zone?->connection_id !== $cloudflare->id || $domain->zone->status !== 'active') {
                $this->migration($plan, $fqdn, $cloudflare, $registrar, $buy);
            }
        }
        $records = $this->records($fqdn, $hosts);
        $this->apexAlias($plan, $fqdn, $records, $domain);
        if ($records !== []) {
            $external = ! $wantsCloudflare && ! ($domain?->zone?->remote_id);
            $plan->step('dns', 'dns_ensure', $external ? 'Entrées DNS à ajouter chez ton DNS actuel' : 'Entrées DNS des routes', Fr::count(count($records), 'entrée').'. Ce qui existe déjà n’est jamais remplacé sans ton accord.', ['records' => $records], ['purchase', 'cf_zone', 'zone_copy']);
        }
        foreach ($hosts as $h) {
            $name = Fqdn::show($h['name'] === '@' ? $fqdn : $h['name'].'.'.$fqdn);
            $hosted = in_array($h['target'], Connectors::with(Platform::class), true);
            $label = match (true) {
                $hosted => "Route {$name} vers {$h['service_label']}",
                $h['target'] === 'external' => "Route {$name} vers {$h['address']}",
                default => "Hôte {$name} sans cible",
            };
            $plan->step('host:'.$h['name'], 'host', $label, $hosted ? "Port {$h['port']}, chemin {$h['path']}, certificat ".($h['certificate'] === 'none' ? 'aucun' : $h['certificate']).'.' : 'Enregistré dans DomainPilot.', ['host' => $h, 'connection_id' => $h['connection_id']], ['purchase', 'dns']);
        }
        if ($wantsCloudflare && $cloudflare && (! $domain || $domain->zone?->status !== 'active' || $domain->zone->connection_id !== $cloudflare->id)) {
            $plan->step('nameservers', 'nameservers', 'Délégation vers Cloudflare', $registrar && $registrar->can('nameservers') ? "Serveurs de noms changés chez {$registrar->name}, après contrôle de l’inventaire et des DS." : 'À faire chez ton registrar : les valeurs exactes seront affichées.', ['connection_id' => $registrar && $registrar->can('nameservers') ? $registrar->id : null], ['cf_zone', 'zone_copy', 'dns']);
            $plan->step('ns_wait', 'ns_wait', 'Propagation DNS', 'Suivie en arrière-plan, sans bloquer le reste.', [], ['nameservers']);
        }
        $this->services($plan, $ws, $fqdn, $c, $domain, $cloudflare, $hosts);

        return $plan;
    }

    /** @param array<string, mixed> $c */
    private function purchase(Plan $plan, Workspace $ws, string $fqdn, array $c, ?Connection $registrar): void
    {
        if (! $registrar || ! $registrar->can('purchase')) {
            $plan->step('purchase', 'manual', "Acheter {$fqdn} chez ton registrar", 'Commande non disponible par API avec cette connexion.', ['instructions' => "Achète {$fqdn} chez ton registrar, puis confirme pour reprendre automatiquement la suite."]);

            return;
        }
        $quote = Quote::where('workspace_id', $ws->id)->where('fqdn', $fqdn)->where('connection_id', $registrar->id)->find($c['quote_id'] ?? null);
        if (! $quote || $quote->expires_at->isPast()) {
            $plan->block('Le devis a expiré. Relance la vérification du prix.');

            return;
        }
        $q = $quote->data;
        if ($q['available'] !== true || $q['first_year'] === null) {
            $plan->block('Disponibilité ou prix non confirmé par le registrar.');

            return;
        }
        $plan->price = ['amount' => (float) $q['first_year'], 'currency' => $q['currency'], 'renewal' => $q['renewal'] === null ? null : (float) $q['renewal'], 'taxes_included' => $q['taxes_included']];
        $plan->step('purchase', 'purchase', "Commander {$fqdn} chez {$registrar->name}", sprintf('%s %s %s pour un an. Prix revérifié juste avant l’envoi.', number_format($q['first_year'], 2, ',', ' '), $q['currency'], $q['taxes_included'] ? 'TTC' : 'HT'), ['connection_id' => $registrar->id, 'quote' => $q]);
        if (! config('domainpilot.purchases_enabled')) {
            $plan->warn('Les commandes réelles sont désactivées sur ce serveur. L’étape d’achat s’arrêtera et te demandera d’acheter toi-même.');
        }
    }

    private function migration(Plan $plan, string $fqdn, Connection $cloudflare, ?Connection $registrar, bool $new): void
    {
        $plan->step('cf_zone', 'cf_zone', 'Zone Cloudflare', 'Réutilisée si elle existe, sinon créée sur l’offre gratuite.', ['connection_id' => $cloudflare->id, 'new_domain' => $new], ['purchase']);
        if (! $new) {
            $source = $registrar && $registrar->can('dns') ? $registrar : null;
            $plan->step('zone_copy', 'zone_copy', 'Copie fidèle de la zone actuelle', $source ? "Lue chez {$source->name}, comparée entrée par entrée." : 'Un export de ta zone actuelle te sera demandé si Cloudflare ne fait pas déjà autorité.', ['connection_id' => $source?->id], ['cf_zone']);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $hosts
     * @return list<array<string, mixed>> hôtes à créer ou modifier
     */
    private function hosts(Plan $plan, Workspace $ws, string $fqdn, array $hosts, ?Domain $domain): array
    {
        $out = $seen = [];
        foreach ($hosts as $h) {
            $h += ['environment' => 'production', 'connection_id' => null, 'service_type' => null, 'service_id' => null, 'service_label' => null, 'compose_service' => null, 'port' => null, 'path' => '/', 'certificate' => 'letsencrypt', 'address' => null, 'redirect_to' => null];
            $name = $h['name'] === '@' ? $fqdn : $h['name'].'.'.$fqdn;
            if (isset($seen[$h['name']])) {
                $plan->block("{$name} est défini deux fois.");
            }
            $seen[$h['name']] = true;
            $current = $domain?->hosts->firstWhere('name', $h['name']);
            if ($current && $this->same($current, $h)) {
                continue;
            }
            if (in_array($h['target'], Connectors::with(Platform::class), true)) {
                $connection = $ws->connections()->where('provider', $h['target'])->find($h['connection_id']);
                $service = $connection ? collect(data_get($connection->inventory, 'services', []))->first(fn ($s) => $s['id'] === $h['service_id'] && $s['type'] === $h['service_type']) : null;
                if (! $connection || ! $service) {
                    $plan->block('Choisis une application '.Connectors::label($h['target'])." pour {$name}.");

                    continue;
                }
                $h['service_label'] = $service['name'];
                $h['port'] = (int) ($h['port'] ?: 80);
                $server = collect(data_get($connection->inventory, 'servers', []))->firstWhere('id', $service['server_id']);
                $h['address'] = $h['address'] ?: ($server['ip'] ?? null);
                if (! filter_var($h['address'], FILTER_VALIDATE_IP)) {
                    $plan->block("Adresse IP publique du serveur inconnue pour {$name}. Renseigne-la dans la route.");
                }
                if ($h['service_type'] === 'compose' && ! $h['compose_service']) {
                    $plan->block("Précise le service Compose visé par {$name}.");
                }
                $api = Connectors::platform($connection);
                if ($refusal = $api->refusal($h)) {
                    $plan->block("{$name} : {$refusal}");
                }
                if ($api::DEPLOY_TO_APPLY) {
                    $plan->warn("{$name} répondra après le prochain déploiement de « {$service['name']} » : redéploie-la depuis l’onglet Routes, une fois la route enregistrée.");
                }
                $this->conflicts($plan, $ws, $name, $h, $current, $api::EXCLUSIVE);
            }
            if ($h['target'] === 'external' && ! $h['address']) {
                $plan->block("Indique l’adresse ou le nom cible de {$name}.");
            }
            $out[] = $h;
        }

        return $out;
    }

    /** Une même adresse ne doit pas être servie par deux applications. @param array<string, mixed> $h */
    private function conflicts(Plan $plan, Workspace $ws, string $name, array $h, ?Host $current, bool $exclusive): void
    {
        $warn = fn (?string $service, ?Connection $c) => $exclusive && $c?->id === (int) $h['connection_id']
            ? $plan->block("{$name} est déjà servi par « {$service} » sur {$c->name}, qui refuse deux applications pour le même nom. Détache d’abord cette route, ou synchronise le serveur si c’est déjà fait.")
            : $plan->warn("{$name} est déjà servi par « {$service} » sur {$c?->name}. Cette route restera en place tant que tu ne la retires pas.");
        // La route que cette fiche connaît : l'inventaire, relu chaque heure, peut ne pas encore la contenir.
        $moved = $current?->hosted() && $current->remote_id && ($current->path ?: '/') === $h['path'] && ($current->service_id !== $h['service_id'] || $current->connection_id !== (int) $h['connection_id']) ? $current : null;
        if ($moved) {
            $warn($moved->service_label, $moved->connection);
        }
        foreach ($ws->connections()->whereIn('provider', Connectors::with(Platform::class))->get() as $c) {
            foreach (data_get($c->inventory, 'services', []) as $s) {
                foreach ($s['domains'] ?? [] as $d) {
                    $same = $s['id'] === $h['service_id'] && $c->id === (int) $h['connection_id'];
                    $told = $moved && $moved->service_id === $s['id'] && $moved->connection_id === $c->id;
                    if (! $same && ! $told && strtolower($d['host']) === $name && ($d['path'] ?? '/') === $h['path']) {
                        $warn($s['name'], $c);
                    }
                }
            }
        }
    }

    /** @param array<string, mixed> $h */
    private function same(Host $a, array $h): bool
    {
        foreach (['environment', 'target', 'connection_id', 'service_id', 'compose_service', 'port', 'path', 'certificate', 'redirect_to'] as $k) {
            if (($a->{$k} ?: null) != ($h[$k] ?: null)) {
                return false;
            }
        }

        return $h['address'] === null || $a->address === $h['address'];
    }

    /** @param list<array<string, mixed>> $hosts @return list<array<string, mixed>> */
    private function records(string $fqdn, array $hosts): array
    {
        $out = [];
        foreach ($hosts as $h) {
            if ($h['target'] === 'none' || ! $h['address']) {
                continue;
            }
            $type = filter_var($h['address'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 'A' : (filter_var($h['address'], FILTER_VALIDATE_IP) ? 'AAAA' : 'CNAME');
            if ($h['name'] === 'www' && $h['redirect_to']) {
                [$type, $h['address']] = ['CNAME', $fqdn];
            }
            // Le proxy s'active à l'étape « proxy », une fois le certificat d'origine valide.
            $out[] = ['type' => $type, 'name' => $h['name'], 'content' => $h['address'], 'ttl' => 1, 'proxied' => (bool) ($h['proxied'] ?? false), 'origin' => $h['target'] === 'external' ? 'manual' : $h['target']];
        }

        return $out;
    }

    /** Un CNAME ne cohabite avec rien : à la racine, il effacerait MX, SPF et validations. @param list<array<string, mixed>> $records */
    private function apexAlias(Plan $plan, string $fqdn, array $records, ?Domain $domain): void
    {
        if (! collect($records)->contains(fn ($r) => $r['name'] === '@' && $r['type'] === 'CNAME')) {
            return;
        }
        $types = collect($domain?->zone?->records)->where('name', '@')->pluck('type')->unique()->diff(['A', 'AAAA', 'CNAME', 'NS', 'SOA']);
        if ($types->isNotEmpty()) {
            $plan->block("{$fqdn} ne peut pas pointer vers un nom d’hôte : ses entrées {$types->implode(', ')} seraient effacées. Indique une adresse IP.");
        }
    }

    /** @param array<string, mixed> $c @param list<array<string, mixed>> $hosts */
    private function services(Plan $plan, Workspace $ws, string $fqdn, array $c, ?Domain $domain, ?Connection $cloudflare, array $hosts): void
    {
        $s = $c['services'] ?? [];
        $new = fn (string $key, string $state) => ($s[$key] ?? false) && ! in_array($domain?->service($state)?->state, ['active', 'pending', 'action_required'], true);
        $web = collect($hosts)->contains(fn ($h) => $h['target'] !== 'none') || $domain?->hosts->contains(fn ($h) => $h->target !== 'none');
        $viaCloudflare = ($s['cloudflare'] ?? false) || $domain?->zone?->connection?->provider === 'cloudflare';
        $needsCloudflare = array_intersect_key(['https_strict' => 'HTTPS strict', 'waf' => 'Le WAF', 'dnssec' => 'DNSSEC'], array_filter($s));
        if ($needsCloudflare !== [] && ! $viaCloudflare) {
            $plan->block(implode(', ', $needsCloudflare).' requiert Cloudflare comme DNS.');
        }
        $hostKeys = array_map(fn ($h) => 'host:'.$h['name'], $hosts);

        if ($new('waf', 'waf')) {
            $plan->step('waf', 'waf', 'Protection WAF', 'Une règle bloque l’accès aux fichiers sensibles. Tes règles actuelles sont conservées, aucun challenge sur les API.', [], ['cf_zone']);
        }
        if ($new('https_strict', 'https_strict')) {
            $web ? $plan->step('https', 'https', 'HTTPS strict', 'Appliqué après contrôle du certificat de chaque origine. HSTS n’est pas activé.', [], [...$hostKeys, 'ns_wait'])
                : $plan->warn('HTTPS strict ignoré : aucun site n’est associé.');
        }
        if (($s['waf'] ?? false) && $viaCloudflare && ($names = $this->unproxied($hosts, $domain, $new('waf', 'waf'))) !== []) {
            $shown = implode(', ', array_map(fn ($n) => Fqdn::show($n === '@' ? $fqdn : $n.'.'.$fqdn), $names));
            $plan->step('proxy', 'proxy', 'Passage par Cloudflare', "Trafic protégé pour {$shown}, une fois le certificat du serveur vérifié. Réversible site par site dans la zone DNS.", ['names' => $names], ['dns', ...$hostKeys, 'ns_wait', 'https', 'waf']);
        }
        if ($new('dnssec', 'dnssec')) {
            $plan->step('dnssec', 'dnssec', 'DNSSEC', 'Signature chez Cloudflare puis publication du DS chez le registrar.', [], ['ns_wait']);
        }
        if ($new('turnstile', 'turnstile')) {
            $cloudflare && $cloudflare->can('turnstile')
                ? $plan->step('turnstile', 'turnstile', 'Widget Turnstile', 'Clé publique et secret créés. L’intégration dans ton application reste à faire.', ['connection_id' => $cloudflare->id])
                : $plan->block('Turnstile requiert une connexion Cloudflare avec la permission « Turnstile ».');
        }
        $this->mail($plan, $ws, $fqdn, $c['mail'] ?? [], $domain);
        if ($new('search_console', 'search_console')) {
            $google = $this->connection($ws, 'google');
            $private = in_array($c['profile'] ?? '', ['staging', 'api', 'private', 'reserved'], true) || ($c['environment'] ?? 'production') !== 'production';
            if ($private) {
                $plan->block('Un staging, une API ou une application privée n’est pas soumis à Search Console.');
            } elseif (! $google) {
                $plan->block('Connecte Google avant d’activer Search Console.');
            } else {
                $plan->step('google', 'google', 'Google Search Console', 'TXT de vérification publié, propriété validée'.(($c['sitemap'] ?? null) ? ', sitemap soumis.' : '. Aucun sitemap soumis.'), ['connection_id' => $google->id, 'sitemap' => $c['sitemap'] ?? null], ['dns', 'ns_wait']);
            }
        }
        $added = array_values(array_filter($hosts, fn ($h) => $h['target'] !== 'none' && ! $domain?->hosts->firstWhere('name', $h['name'])?->hasSite()));
        if (($s['monitoring'] ?? false) && (! $domain?->wants('monitoring') || $added !== [])) {
            $plan->step('monitoring', 'monitoring', 'Monitoring', 'Disponibilité, certificat, DNS et expiration.', $domain?->wants('monitoring') ? ['names' => array_column($added, 'name')] : [], $hostKeys);
        }
        $pages = array_column(array_filter($added, fn ($h) => ! $h['redirect_to']), 'name');
        $root = in_array('@', $pages, true) || $domain?->hosts->firstWhere('name', '@')?->hasSite();
        $captured = $domain?->wants('preview') || ! $root ? $pages : ['@'];
        if (($s['preview'] ?? false) && $web && (! $domain?->wants('preview') || $captured !== [])) {
            $plan->step('preview', 'preview', 'Aperçus visuels', 'Capture bureau et mobile, puis toutes les 24 heures.', ['hosts' => $captured], $hostKeys);
        }
    }

    /**
     * Sites que le WAF ne protégerait pas. Un site retiré du proxy à la main n'est pas repris,
     * sauf si le WAF est demandé pour la première fois ou ne protège encore rien.
     *
     * @param  list<array<string, mixed>>  $hosts
     * @return list<string>
     */
    private function unproxied(array $hosts, ?Domain $domain, bool $first): array
    {
        $names = array_column(array_filter($hosts, fn ($h) => $h['target'] !== 'none'), 'name');
        if ($domain && ($first || $domain->protection()['level'] === 'dns')) {
            $names = [...$names, ...$domain->hosts->filter(fn (Host $h) => $h->hasSite() && $domain->proxied($h) !== true)->pluck('name')->all()];
        }

        return array_values(array_unique(array_filter($names, fn (string $n) => Record::make(['type' => 'A', 'name' => $n, 'content' => '192.0.2.1'])->canBeProxied())));
    }

    /** @param array<string, mixed> $mail */
    private function mail(Plan $plan, Workspace $ws, string $fqdn, array $mail, ?Domain $domain): void
    {
        if (! ($mail['enabled'] ?? false)) {
            return;
        }
        $sender = $mail['fqdn'] ?? $fqdn;
        if ($domain?->mailDomains->contains(fn ($m) => $m->fqdn === $sender && $m->status === 'verified' && $m->key_secret)) {
            return;
        }
        $resend = $this->connection($ws, 'resend');
        if (! $resend) {
            $plan->block('Connecte Resend avant d’activer l’envoi.');

            return;
        }
        $from = $mail['from_address'] ?? 'noreply@'.$sender;
        if (! str_ends_with(strtolower($from), '@'.$sender)) {
            $plan->block("L’adresse d’expédition doit appartenir à {$sender}.");
        }
        $input = ['connection_id' => $resend->id, 'fqdn' => $sender];
        $plan->step('resend_domain', 'resend_domain', 'Domaine d’envoi '.Fqdn::show($sender), 'Réutilisé s’il existe dans ton équipe Resend, sinon créé pour l’envoi seul.', $input + ['from_address' => $from, 'from_name' => $mail['from_name'] ?? null, 'region' => $mail['region'] ?? 'eu-west-1', 'return_path' => $mail['return_path'] ?? null], ['purchase']);
        $plan->step('resend_dns', 'resend_dns', 'Entrées SPF et DKIM', 'Le diff exact te sera présenté pour accord. Tes MX de réception ne changent pas.', $input, ['resend_domain', 'cf_zone', 'zone_copy']);
        $plan->step('resend_verify', 'resend_verify', 'Validation par Resend', 'Suivie en arrière-plan jusqu’au résultat réel.', $input, ['resend_dns', 'ns_wait']);
        $plan->step('resend_key', 'resend_key', 'Clé d’envoi dédiée', "Permission d’envoi limitée à {$sender}, chiffrée dans DomainPilot.", $input, ['resend_verify']);
    }

    private function connection(Workspace $ws, string $provider): ?Connection
    {
        return $ws->connections()->where('provider', $provider)->where('status', 'connected')->orderBy('id')->first();
    }
}
