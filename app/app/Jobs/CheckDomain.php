<?php

namespace App\Jobs;

use App\Application\Discovery;
use App\Application\Dns\ZoneService;
use App\Application\Monitoring\Checker;
use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class CheckDomain implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $domainId)
    {
        $this->onQueue('monitoring');
    }

    /** Expiration, renouvellement et serveurs de noms lus chez le registrar. */
    public static function registrar(Domain $domain): void
    {
        if ($domain->registrar?->can('domains') && $info = Connectors::registrar($domain->registrar)->domain($domain->fqdn)) {
            $domain->update(array_filter(['expires_at' => $info['expires_at'], 'auto_renew' => $info['auto_renew'], 'nameservers' => $info['nameservers']], fn ($v) => $v !== null && $v !== []));
        }
    }

    public function handle(Checker $checker, ZoneService $zones): void
    {
        if (! $domain = Domain::find($this->domainId)) {
            return;
        }
        // Chaque source est indépendante : un fournisseur en panne n'empêche pas les autres contrôles.
        foreach ([
            fn () => self::registrar($domain),
            function () use ($domain): void {
                foreach ($domain->mailDomains as $m) {
                    if ($m->remote_id && $c = $domain->workspace->connection('resend')) {
                        $r = Connectors::resend($c)->domain($m->remote_id);
                        $m->update(['status' => $r['status'], 'records' => $r['records'] ?? $m->records, 'checked_at' => now()]);
                    }
                }
            },
            fn () => $checker->domain($domain),
            fn () => app(Discovery::class)->followDelegation($domain),
            fn () => ($zone = $domain->zone()->first()) ? $zones->sync($zone) : null,
        ] as $task) {
            try {
                $task();
            } catch (ApiException $e) {
                logger()->warning('Contrôle de domaine incomplet', ['domain' => $domain->id, 'kind' => $e->kind]);
            }
        }
    }
}
