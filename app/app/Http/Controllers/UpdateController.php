<?php

namespace App\Http\Controllers;

use App\Application\Audit;
use App\Application\Update;
use App\Jobs\UpdateApplication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class UpdateController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('settings/Update', ['current' => Update::current(), 'available' => Update::available(), 'check' => Update::lastCheck(), 'state' => Update::state()]);
    }

    public function check(): RedirectResponse
    {
        Update::check($this->workspace());

        return back();
    }

    public function state(): JsonResponse
    {
        return response()->json(Update::state());
    }

    public function store(Request $request): RedirectResponse
    {
        $version = $request->validate(['version' => ['present', 'nullable', 'string', 'max:20']])['version'];
        $check = Update::lastCheck();
        abort_unless($check && $check['server'] && $check['backup'] && $check['latest'] === $version && ($version === null || Update::available() !== null), 422, 'Vérifie les mises à jour avant d’installer.');
        [$connection, $compose] = Update::locate($this->workspace()) ?? abort(422, 'DomainPilot ne se trouve plus dans Dokploy.');
        $label = $version ?? "branche {$check['branch']}";
        Cache::lock('domainpilot:update', 10)->block(5, function () use ($connection, $compose, $label): void {
            abort_if(Update::running(), 409, 'Une mise à jour est déjà en cours.');
            Update::begin($label, $connection->id, $compose);
        });
        Audit::log($this->workspace(), 'app.update', "Mise à jour de DomainPilot vers {$label} approuvée", ['version' => Update::current()], ['version' => $label]);
        UpdateApplication::dispatch($connection->id, $compose, $version);

        return back();
    }
}
