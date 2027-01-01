<?php

use App\Http\Controllers\ProbeController;
use App\Http\Controllers\WebhookController;
use App\Infrastructure\Connectors\Connectors;
use App\Infrastructure\Connectors\Platform;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:120,1')->group(function () {
    Route::post('webhooks/resend', [WebhookController::class, 'resend'])->name('webhooks.resend');
    Route::post('webhooks/{platform}/{connection}/{token}', [WebhookController::class, 'deployed'])->whereIn('platform', Connectors::with(Platform::class))->name('webhooks.deployed');
    Route::get('sonde/cibles', [ProbeController::class, 'targets'])->name('probe.targets');
    Route::post('sonde/mesures', [ProbeController::class, 'checks'])->name('probe.checks');
});
