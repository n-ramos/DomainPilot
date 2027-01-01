<?php

namespace App\Providers;

use App\Infrastructure\Demo\DemoResolver;
use App\Infrastructure\Demo\Simulator;
use App\Infrastructure\Net\DnsResolver;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class DemoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! config('domainpilot.demo')) {
            return;
        }
        // Échec au démarrage plutôt qu'un faux succès en production.
        if (! $this->app->environment('local', 'testing')) {
            throw new RuntimeException('DOMAINPILOT_DEMO est interdit hors environnement local.');
        }
        config(['domainpilot.renderer.url' => 'http://renderer.sim.test', 'domainpilot.resend.admin_key' => config('domainpilot.resend.admin_key') ?: 're_demo_admin']);
        $this->app->bind(DnsResolver::class, DemoResolver::class);
        Simulator::install();
    }
}
