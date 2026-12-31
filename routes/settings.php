<?php

declare(strict_types=1);

use App\Http\Controllers\Settings\AppearanceController;
use App\Http\Controllers\Settings\LanguageController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->defaults('audited', true)->name('profile.update');
    Route::patch('settings/language', LanguageController::class)->name('language.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    // The page shows no secret; each change on it needs a fresh second
    // factor for itself (task 11, RequireConfirmation), not the session-wide
    // password confirmation.
    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        // The current password shares the budget of guesses at a factor (re-review N3).
        ->middleware(['throttle:6,1,user-password.update', 'throttle:confirmation-guess'])
        ->defaults('audited', true)->name('user-password.update');

    Route::delete('settings/password', [SecurityController::class, 'destroy'])
        ->middleware('confirmed:change_password')
        ->defaults('audited', true)->name('user-password.destroy');

    Route::get('settings/appearance', AppearanceController::class)->name('appearance.edit');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
