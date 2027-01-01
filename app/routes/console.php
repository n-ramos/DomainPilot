<?php

use App\Application\Notifications\Notifier;
use App\Application\Operations\RunOperation;
use App\Application\Update;
use App\Jobs\CapturePreview;
use App\Jobs\CheckDomain;
use App\Jobs\CheckHost;
use App\Jobs\FetchSearchStats;
use App\Jobs\SendUnreadMail;
use App\Jobs\SyncConnection;
use App\Models\Check;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\Host;
use App\Models\Notification;
use App\Models\Operation;
use App\Models\ServiceState;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('operations:resume', function () {
    $ids = Operation::query()->whereNotNull('approved_at')->where(fn ($q) => $q
        ->where(fn ($q) => $q->where('status', 'waiting')->whereHas('steps', fn ($s) => $s->where('status', 'waiting')->where('next_attempt_at', '<=', now())))
        // Interrompues par un arrêt : le verrou par domaine empêche une double exécution.
        ->orWhere(fn ($q) => $q->where('status', 'queued')->where('updated_at', '<', now()->subMinutes(2)))
        ->orWhere(fn ($q) => $q->where('status', 'running')->where('updated_at', '<', now()->subMinutes(15)))
    )->pluck('id');
    $ids->each(fn ($id) => RunOperation::dispatch($id));
    $this->info($ids->count().' opération(s) reprise(s).');
})->purpose('Reprend les opérations en attente ou interrompues');

Artisan::command('monitor:dispatch', function () {
    Host::query()->where('monitor_enabled', true)->where('target', '!=', 'none')->where('next_check_at', '<=', now())->whereRelation('domain', 'archived_at', null)
        ->each(function (Host $h) {
            $h->update(['next_check_at' => now()->addMinutes($h->monitor_interval)->subSeconds(5)]);
            CheckHost::dispatch($h->id);
        });
})->purpose('Lance les contrôles de disponibilité arrivés à échéance');

Artisan::command('previews:dispatch', function () {
    Host::query()->where('preview_enabled', true)->where('target', '!=', 'none')->whereNull('redirect_to')->where('next_preview_at', '<=', now())->whereRelation('domain', 'archived_at', null)
        ->each(function (Host $h) {
            // Étalement aléatoire pour ne pas tout capturer au même moment.
            $h->update(['next_preview_at' => now()->addHours($h->preview_interval)->addMinutes(random_int(0, 60))]);
            CapturePreview::dispatch($h->id, 'desktop');
            CapturePreview::dispatch($h->id, 'mobile');
        });
})->purpose('Planifie les captures arrivées à échéance');

Artisan::command('domains:check', function () {
    Domain::query()->whereNull('archived_at')->pluck('id')->each(fn ($id, $i) => CheckDomain::dispatch($id)->delay($i * 5));
})->purpose('Contrôle expiration, délégation, zone et authentification mail');

Artisan::command('connections:sync', function () {
    Connection::query()->where('status', '!=', 'disconnected')->pluck('id')->each(fn ($id) => SyncConnection::dispatch($id));
})->purpose('Relit l’inventaire des connexions');

Artisan::command('update:check', function () {
    // L'espace relié au Dokploy qui héberge DomainPilot, sinon le premier : les releases répondent alors.
    $all = Workspace::query()->orderBy('id')->get();
    if ($ws = $all->first(fn (Workspace $w) => Update::locate($w) !== null) ?? $all->first()) {
        Update::check($ws);
        if ($version = Update::available()) {
            // Une fois par version : la clé évite un rappel à chaque passage.
            app(Notifier::class)->bell($ws, null, 'update', "DomainPilot {$version} est disponible", 'Tu utilises la version '.Update::current().'.', "update:{$version}", '/parametres/mise-a-jour');
        }
    }
})->purpose('Cherche une nouvelle version de DomainPilot et l’annonce');

Artisan::command('search:refresh', function () {
    ServiceState::query()->where('service', 'search_console')->where('state', 'active')->pluck('domain_id')->each(fn ($id) => FetchSearchStats::dispatch($id, 30));
})->purpose('Actualise les statistiques Search Console');

Artisan::command('notifications:mail', function () {
    // Au-delà d'un jour, une alerte jamais partie n'est plus une urgence : un expéditeur choisi tard n'envoie pas l'arriéré.
    Notification::query()->whereNull('read_at')->whereNull('mailed_at')->where('kind', '!=', 'test')->whereBetween('created_at', [now()->subDay(), now()->subMinutes(5)])
        ->get(['id', 'user_id', 'created_at'])->groupBy('user_id')->each(function ($rows, $id) {
            $delay = User::find($id)?->workspace()->alertDelay() ?? 5;
            SendUnreadMail::reserve((int) $id, $rows->filter(fn (Notification $n) => $n->created_at <= now()->subMinutes($delay))->modelKeys());
        });
})->purpose('Envoie par email les notifications restées non lues');

Artisan::command('data:prune', function () {
    Check::query()->where('checked_at', '<', now()->subDays((int) config('domainpilot.monitoring.retention_days')))->delete();
    DB::table('check_days')->where('day', '<', now()->subDays((int) config('domainpilot.monitoring.retention_days'))->toDateString())->delete();
    Notification::query()->where('created_at', '<', now()->subDays(90))->delete();
})->purpose('Supprime les mesures au-delà de la durée de conservation');

// Témoin lu par le contrôle de santé du conteneur.
Schedule::call(fn () => touch('/tmp/planificateur'))->everyMinute()->name('planificateur:temoin');
Schedule::command('operations:resume')->everyMinute()->onOneServer()->withoutOverlapping(5);
Schedule::command('monitor:dispatch')->everyMinute()->onOneServer()->withoutOverlapping(5);
Schedule::command('notifications:mail')->everyMinute()->onOneServer()->withoutOverlapping(5);
Schedule::command('previews:dispatch')->everyFiveMinutes()->onOneServer()->withoutOverlapping(5);
Schedule::command('connections:sync')->hourly()->onOneServer();
Schedule::command('domains:check')->dailyAt('05:10')->onOneServer();
Schedule::command('update:check')->twiceDaily(7, 19)->onOneServer();
Schedule::command('search:refresh')->dailyAt('06:20')->onOneServer();
Schedule::command('data:prune')->dailyAt('03:40')->onOneServer();
Schedule::command('horizon:snapshot')->everyFiveMinutes()->onOneServer();
