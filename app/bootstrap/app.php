<?php

use App\Http\Middleware\EnsureSecondFactor;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\StartSession;
use App\Infrastructure\Connectors\ApiException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as BaseStartSession;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);
        // Clés S3 : une espace au début ou à la fin fait partie du nom.
        $middleware->trimStrings(except: ['objet', 'prefixe']);
        $middleware->alias(['mfa' => EnsureSecondFactor::class]);
        // Global : couvre aussi les erreurs hors route, l'API et /up.
        $middleware->prepend(SecurityHeaders::class);
        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ], replace: [BaseStartSession::class => StartSession::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Inertia garde la saisie dans la page : aucun secret n'a à passer par la session.
        $exceptions->dontFlash(['token', 'access_key', 'secret_key', 'key', 'secret', 'url']);
        // Une erreur de fournisseur n'est pas un bug : message clair, formulaire conservé.
        $exceptions->dontReport(ApiException::class);
        $exceptions->render(function (ApiException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return back();
        });
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            // Refus motivé (état dépassé, règle métier) : message sur la page courante plutôt qu'une fenêtre d'erreur.
            if ($request->header('X-Inertia') && $e instanceof HttpExceptionInterface && in_array($e->getStatusCode(), [409, 422], true) && $e->getMessage() !== '') {
                Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

                return back(303);
            }
            if (! $request->expectsJson() && ! $request->is('api/*') && in_array($response->getStatusCode(), [403, 404, 429, 500, 503], true) && ! (config('app.debug') && $response->getStatusCode() === 500)) {
                return Inertia::render('Error', ['status' => $response->getStatusCode()])->toResponse($request)->setStatusCode($response->getStatusCode());
            }

            return $response->getStatusCode() === 419 ? back()->with('status', 'La session a expiré. Recommence.') : $response;
        });
    })->create();
