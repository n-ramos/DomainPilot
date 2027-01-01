<?php

namespace App\Application\Monitoring;

use App\Infrastructure\Net\BlockedDestination;
use App\Infrastructure\Net\DnsResolver;
use App\Infrastructure\Net\SafeHttp;
use App\Infrastructure\Net\UnresolvedHost;
use App\Models\Check;
use App\Models\Domain;
use App\Models\Host;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

final class Checker
{
    public function __construct(private SafeHttp $http, private DnsResolver $dns, private Incidents $incidents) {}

    public function host(Host $host): Check
    {
        return $this->record($host, $this->measure($host));
    }

    /** @return array{status: string, http_status?: int, latency_ms?: int, certificate_expires_at?: ?int, error?: string} */
    private function measure(Host $host): array
    {
        try {
            $r = $this->http->get('https://'.$host->fqdn().($host->health_path ?: $host->path));
        } catch (BlockedDestination $e) {
            return ['status' => 'unknown', 'error' => $e->getMessage()];
        } catch (UnresolvedHost) {
            return ['status' => 'down', 'error' => 'Résolution DNS impossible.'];
        } catch (ConnectionException $e) {
            if (str_contains($e->getMessage(), 'aborted by') || str_contains($e->getMessage(), 'progress')) {
                return ['status' => 'up', 'error' => 'Page de plus de 5 Mo, lecture arrêtée.'];
            }

            return ['status' => 'down', 'error' => match (true) {
                str_contains($e->getMessage(), 'SSL') => 'Certificat TLS refusé.',
                str_contains($e->getMessage(), 'timed out') => 'Délai dépassé.',
                default => 'Connexion impossible.',
            }];
        }

        return ['http_status' => $r['response']->status(), 'latency_ms' => $r['ms'], 'certificate_expires_at' => $r['certificate_expires_at']] + $this->verdict($host, $r['response']);
    }

    /** @return array{status: string, error?: string} */
    private function verdict(Host $host, Response $r): array
    {
        if ($r->header('cf-mitigated') !== '') {
            return ['status' => 'unknown', 'error' => 'Un challenge Cloudflare bloque la sonde. Il n’est pas contourné.'];
        }
        if ($r->status() === 404 && trim($r->body()) === '404 page not found') {
            return ['status' => 'down', 'error' => 'Traefik ne trouve aucune application à cette adresse : service arrêté ou route absente.'];
        }
        // Une API ou un WebSocket n'a pas de page d'accueil. Un site qui en avait une et répond 404 reste une panne.
        // Panne encore ouverte : la purge des anciens contrôles ne doit pas la refermer.
        if ($r->status() === 404 && ! $host->health_path && ! $host->checks()->where('http_status', '<', 400)->exists() && ! $host->incidents()->where('kind', 'down')->whereNull('resolved_at')->exists()) {
            return ['status' => 'up'];
        }
        // 401 et 403 prouvent que l'application répond : cas normal d'une application privée.
        $up = $r->status() < 400 || in_array($r->status(), [401, 403, 405, 429], true);

        return $up ? ['status' => 'up'] : ['status' => 'down', 'error' => 'Réponse HTTP '.$r->status().'.'];
    }

    /** @param array<string, mixed> $m */
    public function record(Host $host, array $m, string $source = 'local'): Check
    {
        $maintenance = $host->domain->maintenanceWindows()->where('starts_at', '<=', now())->where('ends_at', '>=', now())->exists();
        $check = $host->checks()->create(['source' => $source, 'maintenance' => $maintenance, 'checked_at' => now()] + $m);
        if ($maintenance) {
            return $check;
        }
        // Une clé par source : la sonde externe qui voit le site ne referme pas la panne vue d'ici, et inversement.
        // ponytail: une sonde supprimée laisse son incident ouvert jusqu'à l'arrêt de la surveillance de l'hôte ; le fermer à sa suppression si cela se produit.
        $key = "host:{$host->id}:down".($source === 'local' ? '' : ":{$source}");
        $seen = $source === 'local' ? $host->label() : "{$host->label()} ({$source})";
        if ($check->status === 'up') {
            $this->incidents->resolve($key, $seen.' est de nouveau disponible.');
        } elseif ($check->status === 'down') {
            $need = (int) config('domainpilot.monitoring.failures_before_incident');
            $last = $host->checks()->where('source', $source)->latest('id')->limit($need)->pluck('status');
            if ($last->count() === $need && $last->every(fn ($s) => $s === 'down')) {
                $this->incidents->open($host->domain, $host, 'down', $key, $seen.' : '.$check->error);
            }
        }
        if ($check->certificate_expires_at) {
            $certKey = "host:{$host->id}:certificate";
            $days = (int) floor(now()->diffInDays($check->certificate_expires_at));
            $days <= config('domainpilot.monitoring.certificate_expiry_days')
                ? $this->incidents->open($host->domain, $host, 'certificate', $certKey, $days < 0 ? "Certificat de {$host->label()} : expiré." : "Certificat de {$host->label()} : expire dans {$days} jours.")
                : $this->incidents->resolve($certKey, "Certificat de {$host->label()} renouvelé.");
        }

        return $check;
    }

    /** Contrôles quotidiens du domaine : expiration, délégation, authentification des emails. */
    public function domain(Domain $domain): void
    {
        $key = "domain:{$domain->id}:expiry";
        if ($domain->expires_at) {
            $days = (int) floor(now()->diffInDays($domain->expires_at));
            $soon = $days <= config('domainpilot.monitoring.domain_expiry_days');
            // Un domaine déjà expiré alerte même en renouvellement automatique : c'est que ce renouvellement a échoué.
            if ($days < 0 || ($soon && $domain->auto_renew !== true)) {
                $this->incidents->open($domain, null, 'expiry', $key, $days < 0 ? "{$domain->unicode} a expiré." : "{$domain->unicode} expire dans {$days} jours.");
            } else {
                $this->incidents->resolve($key, $soon ? "{$domain->unicode} : renouvellement automatique activé." : "{$domain->unicode} est renouvelé.");
            }
        }
        // La délégation publique fait foi : certains registrars ne la communiquent pas.
        if ($public = $this->dns->nameservers($domain->fqdn)) {
            $domain->update(['nameservers' => $public]);
        }
        $expected = collect((array) data_get($domain->service('cloudflare')?->data, 'nameservers'))->sort()->values()->all();
        if ($domain->zone?->status === 'active' && $expected !== []) {
            $actual = $this->dns->nameservers($domain->fqdn);
            $key = "domain:{$domain->id}:delegation";
            if ($actual !== []) {
                array_intersect($expected, $actual) === []
                    ? $this->incidents->open($domain, null, 'dns', $key, "{$domain->unicode} n’est plus délégué à Cloudflare.")
                    : $this->incidents->resolve($key, "Délégation de {$domain->unicode} rétablie.");
            }
        }
        foreach ($domain->mailDomains as $mail) {
            $dmarc = collect($this->dns->txt('_dmarc.'.$mail->fqdn))->first(fn ($t) => stripos($t, 'v=DMARC1') === 0);
            $domain->setService('dmarc', $dmarc ? 'active' : 'action_required', $dmarc ? null : 'Aucune politique DMARC publiée.', ['value' => $dmarc]);
        }
    }
}
