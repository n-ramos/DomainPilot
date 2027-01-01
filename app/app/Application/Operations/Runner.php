<?php

namespace App\Application\Operations;

use App\Application\Audit;
use App\Application\Dns\ZoneDrift;
use App\Application\Notifications\Notifier;
use App\Infrastructure\Connectors\ApiException;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\OperationStep;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/** Exécute les étapes dont les prérequis sont remplis ; ce qui a réussi n'est jamais rejoué. */
final class Runner
{
    public const HANDLERS = [
        'purchase' => Steps\PurchaseDomain::class,
        'manual' => Steps\ManualStep::class,
        'cf_zone' => Steps\EnsureCloudflareZone::class,
        'zone_copy' => Steps\CopyZone::class,
        'dns_ensure' => Steps\EnsureRecords::class,
        'dns_change' => Steps\ApplyZoneChanges::class,
        'nameservers' => Steps\SwitchNameservers::class,
        'ns_wait' => Steps\WaitForDelegation::class,
        'host' => Steps\AttachHost::class,
        'host_detach' => Steps\DetachHost::class,
        'https' => Steps\ConfigureHttps::class,
        'waf' => Steps\ConfigureWaf::class,
        'proxy' => Steps\EnableProxy::class,
        'dnssec' => Steps\EnableDnssec::class,
        'turnstile' => Steps\CreateTurnstileWidget::class,
        'resend_domain' => Steps\EnsureResendDomain::class,
        'resend_dns' => Steps\PublishResendRecords::class,
        'resend_verify' => Steps\VerifyResendDomain::class,
        'resend_key' => Steps\CreateResendKey::class,
        'google' => Steps\ConnectSearchConsole::class,
        'monitoring' => Steps\EnableMonitoring::class,
        'preview' => Steps\EnablePreviews::class,
        'dokploy_env' => Steps\UpdateDokployEnvironment::class,
        'dokploy_redeploy' => Steps\RedeployService::class,
    ];

    private const MAX_TRANSIENT = 12;

    /** @throws LockTimeoutException si une autre opération travaille sur ce domaine */
    public function run(Operation $operation): void
    {
        $key = 'operation:'.($operation->domain_id ? 'domain:'.$operation->domain_id : $operation->id);
        Cache::lock($key, 900)->block(3, fn () => $this->execute($operation->fresh() ?? $operation));
    }

    private function execute(Operation $operation): void
    {
        if ($operation->approved_at === null || in_array($operation->status, ['cancelled', 'succeeded', 'draft'], true)) {
            return;
        }
        $operation->update(['status' => 'running']);
        $domain = $operation->domain()->firstOrFail();
        $done = $operation->steps->where('status', 'succeeded')->pluck('key')->all();

        foreach ($operation->steps as $step) {
            if ($step->status === 'succeeded' || $step->status === 'failed' || $step->status === 'action_required') {
                continue;
            }
            if ($step->next_attempt_at?->isFuture() || array_diff($step->depends_on ?? [], $done) !== []) {
                continue;
            }
            if ($this->runStep($step, $domain->refresh()) === 'succeeded') {
                $done[] = $step->key;
            }
        }
        $this->conclude($operation->load('steps'));
    }

    private function runStep(OperationStep $step, Domain $domain): string
    {
        $step->update(['status' => 'running', 'attempts' => $step->attempts + 1, 'started_at' => $step->started_at ?? now()]);
        // Pannes consécutives seulement : les relectures d'une attente normale ne comptent pas.
        $transient = 0;
        try {
            /** @var Step $handler */
            $handler = app(self::HANDLERS[$step->handler]);
            $result = $handler->run($step, $domain);
        } catch (ZoneDrift $e) {
            $result = Result::action($e->getMessage());
        } catch (ApiException $e) {
            $transient = $e->transient() ? 1 + (int) data_get($step->output, 'transient', 0) : 0;
            $result = $transient > 0 && $transient < self::MAX_TRANSIENT
                ? Result::wait($e->getMessage(), $e->retryAfter ?? min(3600, 15 * 2 ** min(8, $transient)))
                : Result::fail($e->getMessage());
        } catch (InvalidArgumentException $e) {
            $result = Result::fail($e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $result = Result::fail('Erreur interne pendant cette étape. Le détail est dans les journaux du serveur.');
        }
        $step->update([
            'status' => $result->status,
            'message' => $result->message,
            // « notice » identifie cet arrêt : un second arrêt identique préviendra de nouveau.
            // Une proposition précédente ne reste pas approuvable après un nouveau passage.
            'output' => array_merge(array_diff_key($step->output ?? [], array_flip(['diff', 'diff_hash', 'confirmable', 'needs_import', 'copy', 'lost'])), $result->output, ['transient' => $transient], in_array($result->status, Operation::STOPPED, true) ? ['notice' => (string) Str::ulid()] : []),
            'next_attempt_at' => $result->status === 'waiting' ? now()->addSeconds($result->retryIn) : null,
            'finished_at' => $result->status === 'succeeded' ? now() : null,
        ]);
        if ($result->status !== 'waiting') {
            Audit::log($domain, 'operation.step', $step->label.' : '.['succeeded' => 'terminé', 'failed' => 'échec', 'action_required' => 'action requise'][$result->status], null, ['message' => $result->message], $result->status === 'failed' ? 'error' : 'info', $step->operation->user_id);
        }

        return $result->status;
    }

    private function conclude(Operation $operation): void
    {
        $statuses = $operation->steps->pluck('status');
        $done = $operation->steps->where('status', 'succeeded')->pluck('key')->all();
        $runnable = $operation->steps->first(fn (OperationStep $s) => $s->status === 'pending' && array_diff($s->depends_on ?? [], $done) === []);
        $status = match (true) {
            $statuses->every(fn ($s) => $s === 'succeeded') => 'succeeded',
            $runnable !== null => 'queued',
            $statuses->contains('waiting') => 'waiting',
            $statuses->contains('action_required') => 'action_required',
            default => 'failed',
        };
        $operation->update(['status' => $status, 'finished_at' => $status === 'succeeded' ? now() : null]);
        $this->announce($operation, $status);
        // Les attentes plus longues sont reprises par la commande planifiée operations:resume, y compris après un redémarrage.
        $delay = $status === 'queued' ? 0 : ($status === 'waiting' ? (int) now()->diffInSeconds($operation->steps->where('status', 'waiting')->min('next_attempt_at')) : null);
        if ($delay !== null && $delay < 60 && config('queue.default') !== 'sync') {
            RunOperation::dispatch($operation->id)->delay(max(1, $delay));
        }
        $domain = $operation->domain()->first();
        if ($domain && in_array($domain->state, ['pending', 'reserved'], true) && ! $operation->steps->contains(fn ($s) => $s->handler === 'purchase' && $s->status !== 'succeeded')) {
            $hosted = $domain->hosts()->where('target', '!=', 'none')->exists();
            // Sans site, le domaine n'est « réservé » qu'une fois l'opération achevée : il peut encore en recevoir un.
            if ($hosted || $status === 'succeeded') {
                $domain->update(['state' => $hosted ? 'active' : 'reserved']);
            }
        }
    }

    /** Prévient dès qu'une étape a besoin de quelqu'un, même si une autre attend encore, ou quand tout s'achève après que l'écran a pu être quitté. */
    private function announce(Operation $operation, string $status): void
    {
        $latest = $operation->steps->whereIn('status', Operation::STOPPED)->sortByDesc(fn (OperationStep $s) => (string) data_get($s->output, 'notice'))->first();
        [$kind, $body] = match ($latest->status ?? $status) {
            'action_required' => ['action', 'Une étape attend ta validation.'],
            'failed' => ['failed', 'Une étape a échoué. Les étapes réussies sont conservées.'],
            'succeeded' => ['done', 'Toutes les étapes sont terminées.'],
            default => [null, null],
        };
        if ($kind && ($latest || $operation->created_at->lt(now()->subMinutes(2)))) {
            $key = $latest ? (data_get($latest->output, 'notice') ?? $latest->id) : $status;
            app(Notifier::class)->bell($operation->workspace, $operation->domain()->first(), $kind, $operation->title, $body, "operation:{$operation->id}:{$key}", "/operations/{$operation->id}");
        }
    }

    /** Relance uniquement ce qui n'a pas abouti. */
    public function resume(Operation $operation, ?OperationStep $only = null): void
    {
        foreach ($operation->steps as $step) {
            if (($only && $only->id !== $step->id) || ! in_array($step->status, ['failed', 'action_required', 'waiting'], true)) {
                continue;
            }
            $step->update([
                'status' => 'pending', 'message' => null, 'next_attempt_at' => null, 'attempts' => 0,
                'output' => ['transient' => 0] + ($step->output ?? []),
                // Une commande envoyée garde sa trace : elle sera réconciliée, jamais renvoyée. Une demande dont on attend le résultat non plus.
                'submitted_at' => $step->handler === 'purchase' || $step->status === 'waiting' ? $step->submitted_at : null,
            ]);
        }
        $operation->update(['status' => 'queued']);
        RunOperation::dispatch($operation->id)->afterCommit();
    }
}
