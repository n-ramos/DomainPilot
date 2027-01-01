<?php

namespace App\Providers;

use App\Models\Connection;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /** Un identifiant non numérique répond 404 au lieu d'une erreur PostgreSQL. Posé ici : Fortify déclare ses routes avant boot(). */
    public function register(): void
    {
        foreach (['preview', 'channel', 'probe', 'project', 'template', 'device', 'notification', 'host', 'mail', 'window', 'version', 'step', 'passkey'] as $id) {
            Route::pattern($id, '[0-9]{1,18}');
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        TrustProxies::at(config('domainpilot.trusted_proxies'));
        DevCommands::artisan('schedule:work', 'planificateur');
        $this->configureDefaults();
        $this->configureAccess();
    }

    /** Une ressource hors de portée répond 404 : son existence n'est pas révélée. */
    private function configureAccess(): void
    {
        Gate::define('own', fn (User $user) => $user->isOwner());

        $user = fn (): User => Auth::user() instanceof User ? Auth::user() : abort(404);
        Route::bind('domain', fn (string $id) => Domain::query()->visibleTo($user())->findOrFail((int) $id));
        Route::bind('operation', fn (string $id) => Operation::query()->where('workspace_id', $user()->workspace()->id)->whereIn('domain_id', Domain::query()->visibleTo($user())->select('id'))->findOrFail($id));
        Route::bind('connection', fn (string $id) => Connection::query()->when(! request()->is('api/*'), fn ($q) => $q->where('workspace_id', $user()->workspace()->id))->where('status', '!=', 'disconnected')->findOrFail((int) $id));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // Pas d'appel à un service externe pour vérifier un mot de passe.
        Password::defaults(fn (): Password => app()->isProduction() ? Password::min(12)->mixedCase()->numbers() : Password::min(8));
    }
}
