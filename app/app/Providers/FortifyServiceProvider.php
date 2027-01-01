<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;

/** Ni inscription, ni réinitialisation par email : les comptes se gèrent en ligne de commande. */
class FortifyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', ['status' => $request->session()->get('status')]));
        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));
        Fortify::confirmPasswordView(fn () => Inertia::render('auth/ConfirmPassword'));

        Fortify::authenticateUsing(fn (Request $request) => $this->authenticate($request));

        RateLimiter::for('two-factor', fn (Request $r) => [
            Limit::perMinute(5)->by($r->session()->get('login.id')),
            Limit::perHour(20)->by('heure|'.$r->session()->get('login.id')),
        ]);
        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute(5)->by(Str::transliterate(Str::lower((string) $r->input(Fortify::username())).'|'.$r->ip())),
            Limit::perMinute(20)->by('ip|'.$r->ip()),
            // Vaut aussi quand l'adresse IP change à chaque essai. Large : un tiers ne doit pas bloquer le compte à peu de frais.
            Limit::perMinute(30)->by('email|'.Str::transliterate(Str::lower((string) $r->input(Fortify::username())))),
        ]);
        RateLimiter::for('passkeys', fn (Request $r) => Limit::perMinute(10)->by(($r->input('credential.id') ?: $r->session()->getId()).'|'.$r->ip()));
    }

    /** Mot de passe correct. Une clé d'accès sans application d'authentification est le seul second facteur : le mot de passe ne suffit pas. */
    private function authenticate(Request $request): ?User
    {
        $provider = Auth::guard('web')->getProvider();
        $credentials = $request->only(Fortify::username(), 'password');
        $user = $provider->retrieveByCredentials($credentials);
        if (! $user instanceof User || ! $provider->validateCredentials($user, $credentials)) {
            return null;
        }
        if (! $user->hasEnabledTwoFactorAuthentication() && $user->passkeys()->exists()) {
            throw ValidationException::withMessages([Fortify::username() => 'Ce compte est protégé par une clé d’accès. Utilise le bouton « Utiliser une clé d’accès ».']);
        }
        $provider->rehashPasswordIfRequired($user, $credentials);

        return $user;
    }
}
