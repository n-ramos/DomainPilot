<?php

use App\Http\Controllers\ConnectionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DomainController;
use App\Http\Controllers\HostController;
use App\Http\Controllers\JournalController;
use App\Http\Controllers\MailController;
use App\Http\Controllers\MonitoringController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OperationController;
use App\Http\Controllers\PreviewController;
use App\Http\Controllers\ProtectionController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StorageController;
use App\Http\Controllers\WizardController;
use App\Http\Controllers\ZoneController;
use Illuminate\Support\Facades\Route;

/*
 * Trois niveaux : lecture (membre du projet), « can:update,domain » (éditeur du projet), « can:own » (propriétaire).
 * « password.confirm » demande une réauthentification récente (15 minutes) avant une action sensible.
 */
// Publique : exigée par Google pour publier l'écran d'autorisation.
Route::inertia('confidentialite', 'auth/Privacy')->name('privacy');

Route::middleware(['auth', 'mfa'])->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::get('domaines', [DomainController::class, 'index'])->name('domains.index');
    Route::get('zones-dns', [ZoneController::class, 'index'])->name('zones.index');
    Route::get('messagerie', [MailController::class, 'index'])->name('mail.index');
    Route::get('securite', [ProtectionController::class, 'index'])->name('security.index');
    Route::get('search-console', [SearchController::class, 'index'])->name('search.index');
    Route::get('monitoring', [MonitoringController::class, 'index'])->name('monitoring.index');
    Route::get('journal', JournalController::class)->name('journal.index');
    Route::controller(NotificationController::class)->prefix('notifications')->name('notifications.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('recentes', 'recent')->name('recent');
        Route::get('{notification}/ouvrir', 'open')->whereNumber('notification')->name('open');
        Route::post('lues', 'readAll')->name('read');
        Route::get('appareils/cle', 'key')->name('key');
        Route::post('appareils', 'subscribe')->middleware('throttle:10,1,notifications.subscribe')->name('subscribe');
        Route::post('appareils/desactiver', 'unsubscribe')->name('unsubscribe');
        Route::delete('appareils/{device}', 'forget')->name('forget');
        Route::post('test', 'test')->middleware('throttle:5,1,notifications.test')->name('test');
    });
    Route::patch('preferences', [SettingsController::class, 'preferences'])->name('preferences.update');
    Route::get('apercus/{preview}/{variant}', [PreviewController::class, 'image'])->whereIn('variant', ['image', 'thumb', 'diff'])->name('previews.image');
    Route::post('apercus/{preview}/reference', [PreviewController::class, 'reference'])->name('previews.reference');
    Route::get('operations/{operation}', [OperationController::class, 'show'])->name('operations.show');

    Route::middleware('can:own')->group(function () {
        Route::get('domaines/nouveau', [WizardController::class, 'create'])->name('wizard.create');
        Route::post('domaines/devis', [WizardController::class, 'quote'])->middleware('throttle:30,1,wizard.quote')->name('wizard.quote');
        Route::post('domaines/plan', [WizardController::class, 'plan'])->middleware('throttle:120,1,wizard.plan')->name('wizard.plan');
        Route::post('domaines', [WizardController::class, 'store'])->middleware('password.confirm')->name('domains.store');
        Route::post('domaines/import', [DomainController::class, 'import'])->name('domains.import');
        Route::post('modeles', [WizardController::class, 'saveTemplate'])->name('templates.store');
        Route::delete('modeles/{template}', [WizardController::class, 'removeTemplate'])->name('templates.destroy');
        Route::post('projets', [DomainController::class, 'project'])->name('projects.store');
        Route::patch('projets/{project}', [DomainController::class, 'project'])->name('projects.update');
        Route::delete('projets/{project}', [DomainController::class, 'removeProject'])->name('projects.destroy');

        Route::prefix('domaines/{domain}')->group(function () {
            Route::get('configurer', [WizardController::class, 'edit'])->name('wizard.edit');
            Route::post('plan', [WizardController::class, 'plan'])->middleware('throttle:120,1,domains.plan')->name('domains.plan');
            Route::post('sites', [DomainController::class, 'track'])->name('domains.track');
            Route::post('archive', [DomainController::class, 'archive'])->name('domains.archive');
            Route::middleware('password.confirm')->group(function () {
                Route::put('configurer', [WizardController::class, 'update'])->name('domains.configure');
                Route::delete('/', [DomainController::class, 'destroy'])->name('domains.destroy');
                Route::post('cloudflare/reglage', [ProtectionController::class, 'setting'])->name('cloudflare.setting');
                Route::post('turnstile/secret', [ProtectionController::class, 'revealSecret'])->name('turnstile.reveal');
                Route::post('turnstile/rotation', [ProtectionController::class, 'rotateSecret'])->name('turnstile.rotate');
                Route::delete('turnstile', [ProtectionController::class, 'deleteWidget'])->name('turnstile.destroy');
                Route::scopeBindings()->group(function () {
                    Route::post('hotes/{host}/detacher', [HostController::class, 'detach'])->name('hosts.detach');
                    Route::post('hotes/{host}/environnement/appliquer', [HostController::class, 'applyEnvironment'])->name('hosts.environment.apply');
                    Route::post('hotes/{host}/redeployer', [HostController::class, 'redeploy'])->name('hosts.redeploy');
                    Route::post('mail/{mail}/cle', [MailController::class, 'reveal'])->name('mail.reveal');
                    Route::post('mail/{mail}/rotation', [MailController::class, 'rotate'])->name('mail.rotate');
                    Route::patch('mail/{mail}', [MailController::class, 'update'])->name('mail.update');
                });
            });
            Route::scopeBindings()->group(function () {
                Route::post('hotes/{host}/environnement', [HostController::class, 'environment'])->name('hosts.environment');
                Route::post('mail/{mail}/test', [MailController::class, 'test'])->middleware('throttle:5,1,mail.test')->name('mail.test');
            });
            Route::post('seo/sitemap', [SearchController::class, 'sitemap'])->name('search.sitemap');
        });

        Route::prefix('operations/{operation}')->group(function () {
            Route::post('reprendre/{step?}', [OperationController::class, 'resume'])->middleware('password.confirm')->name('operations.resume');
            Route::post('arreter', [OperationController::class, 'cancel'])->name('operations.cancel');
            Route::post('etapes/{step}/approuver', [OperationController::class, 'approve'])->middleware('password.confirm')->name('operations.approve');
        });

        Route::get('serveurs', [ServerController::class, 'index'])->name('servers.index');
        Route::get('serveurs/{connection}/deploiements', [ServerController::class, 'deployments'])->name('servers.deployments');
        Route::controller(StorageController::class)->prefix('stockage')->name('storage.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('{connection}', 'store')->middleware(['password.confirm', 'throttle:10,1,storage.store'])->name('store');
            Route::get('{connection}/{bucket}', 'show')->name('show');
            Route::get('{connection}/{bucket}/objets', 'objects')->middleware('throttle:120,1,storage.objects')->name('objects');
            Route::get('{connection}/{bucket}/telecharger', 'download')->middleware(['password.confirm', 'throttle:60,1,storage.download'])->name('download');
        });
        Route::get('connexions', [ConnectionController::class, 'index'])->name('connections.index');
        Route::put('connexions/automatique', [ConnectionController::class, 'auto'])->middleware('throttle:10,1,connections.auto')->name('connections.auto');
        Route::post('connexions/{connection}/synchroniser', [ConnectionController::class, 'sync'])->middleware('throttle:20,1,connections.sync')->name('connections.sync');
        Route::get('google/retour', [SearchController::class, 'callback'])->name('google.callback');
        Route::middleware('password.confirm')->group(function () {
            Route::post('google/connexion', [SearchController::class, 'connect'])->name('google.connect');
            Route::post('connexions', [ConnectionController::class, 'store'])->name('connections.store');
            Route::patch('connexions/{connection}', [ConnectionController::class, 'update'])->name('connections.update');
            Route::delete('connexions/{connection}', [ConnectionController::class, 'destroy'])->name('connections.destroy');
            Route::put('parametres/expediteur', [SettingsController::class, 'sender'])->name('workspace.sender');
            Route::post('parametres/canaux', [SettingsController::class, 'addChannel'])->name('channels.store');
            Route::delete('parametres/canaux/{channel}', [SettingsController::class, 'removeChannel'])->name('channels.destroy');
            Route::post('parametres/sondes', [SettingsController::class, 'addProbe'])->name('probes.store');
            Route::delete('parametres/sondes/{probe}', [SettingsController::class, 'removeProbe'])->name('probes.destroy');
        });
        Route::get('parametres/espace', [SettingsController::class, 'workspacePage'])->name('workspace.edit');
        Route::post('parametres/canaux/{channel}/bascule', [SettingsController::class, 'toggleChannel'])->name('channels.toggle');
        Route::post('parametres/canaux/{channel}/test', [SettingsController::class, 'testChannel'])->middleware('throttle:5,1,channels.test')->name('channels.test');
    });

    Route::prefix('domaines/{domain}')->group(function () {
        Route::get('/', [DomainController::class, 'show'])->name('domains.show');
        Route::get('zone/export/{format}', [ZoneController::class, 'export'])->whereIn('format', ['json', 'bind'])->name('zones.export');
        Route::get('cloudflare', [ProtectionController::class, 'live'])->middleware('throttle:20,1,cloudflare.live')->name('cloudflare.live');

        Route::middleware('can:update,domain')->group(function () {
            Route::patch('/', [DomainController::class, 'update'])->name('domains.update');
            Route::post('controler', [DomainController::class, 'check'])->middleware('throttle:10,1,domains.check')->name('domains.check');
            Route::post('zone/previsualiser', [ZoneController::class, 'preview'])->name('zones.preview');
            Route::post('zone/lire', [ZoneController::class, 'parse'])->name('zones.parse');
            Route::post('zone/inventaire', [ZoneController::class, 'inventory'])->name('zones.inventory');
            Route::post('zone/synchroniser', [ZoneController::class, 'sync'])->middleware('throttle:20,1,zones.sync')->name('zones.sync');
            Route::post('zone/versions/{version}', [ZoneController::class, 'version'])->name('zones.version');
            Route::post('zone/appliquer', [ZoneController::class, 'apply'])->middleware('password.confirm')->name('zones.apply');
            Route::post('cloudflare/purger', [ProtectionController::class, 'purge'])->middleware('throttle:5,1,cloudflare.purge')->name('cloudflare.purge');
            Route::post('turnstile/controle', [ProtectionController::class, 'verifyWidget'])->middleware('throttle:10,1,turnstile.verify')->name('turnstile.verify');
            Route::post('seo/actualiser', [SearchController::class, 'refresh'])->middleware('throttle:10,1,search.refresh')->name('search.refresh');
            Route::post('maintenance', [MonitoringController::class, 'maintenance'])->name('maintenance.store');
            Route::scopeBindings()->group(function () {
                Route::delete('maintenance/{window}', [MonitoringController::class, 'endMaintenance'])->name('maintenance.destroy');
                Route::patch('hotes/{host}', [HostController::class, 'update'])->name('hosts.update');
                Route::post('hotes/{host}/controler', [HostController::class, 'check'])->middleware('throttle:20,1,hosts.check')->name('hosts.check');
                Route::post('hotes/{host}/capturer', [HostController::class, 'capture'])->middleware('throttle:6,1,hosts.capture')->name('hosts.capture');
                Route::post('mail/{mail}/relire', [MailController::class, 'refresh'])->middleware('throttle:10,1,mail.refresh')->name('mail.refresh');
            });
        });
    });
});

require __DIR__.'/settings.php';
