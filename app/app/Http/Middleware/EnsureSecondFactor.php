<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** Sans second facteur ni passkey, seule la page de sécurité du compte est accessible. */
class EnsureSecondFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! config('domainpilot.require_mfa') || ! $user || $user->hasEnabledTwoFactorAuthentication() || $user->passkeys()->exists()) {
            return $next($request);
        }
        if ($request->expectsJson()) {
            abort(403, 'Active d’abord un second facteur ou une passkey.');
        }
        Inertia::flash('toast', ['type' => 'warning', 'message' => 'Active un second facteur ou une passkey pour accéder à ton espace.']);

        return redirect()->route('security.edit');
    }
}
