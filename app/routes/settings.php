<?php

use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UpdateController;
use Illuminate\Support\Facades\Route;

// Accessible sans second facteur : c'est ici qu'on l'active.
Route::middleware('auth')->group(function () {
    Route::redirect('parametres', '/parametres/profil');
    Route::get('parametres/securite', [SecurityController::class, 'edit'])->middleware('password.confirm')->name('security.edit');
    Route::put('parametres/mot-de-passe', [SecurityController::class, 'update'])->middleware('throttle:6,1,user-password.update')->name('user-password.update');
    Route::delete('parametres/sessions/{id}', [SettingsController::class, 'endSession'])->middleware('password.confirm')->name('sessions.destroy');
});

Route::middleware(['auth', 'mfa'])->group(function () {
    Route::get('parametres/profil', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('parametres/profil', [ProfileController::class, 'update'])->middleware('password.confirm')->name('profile.update');
    Route::inertia('parametres/apparence', 'settings/Appearance')->name('appearance.edit');
    Route::controller(UpdateController::class)->middleware('can:own')->prefix('parametres/mise-a-jour')->name('update.')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::get('etat', 'state')->name('state');
        Route::post('verifier', 'check')->middleware('throttle:10,1,update.check')->name('check');
        Route::post('/', 'store')->middleware('password.confirm')->name('store');
    });
});

Route::get('.well-known/passkey-endpoints', fn () => response()->json(['enroll' => route('security.edit'), 'manage' => route('security.edit')]))->name('well-known.passkeys');
