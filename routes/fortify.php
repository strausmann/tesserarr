<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Controllers\Account\PasskeyDeleteController;
use App\Http\Controllers\Account\TotpSetupController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\ConfirmablePasswordController;
use Laravel\Fortify\Http\Controllers\ConfirmedPasswordStatusController;
use Laravel\Fortify\Http\Controllers\ConfirmedTwoFactorAuthenticationController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticationController;
use Laravel\Passkeys\Http\Controllers\PasskeyConfirmationController;
use Laravel\Passkeys\Http\Controllers\PasskeyLoginController;
use Laravel\Passkeys\Http\Controllers\PasskeyRegistrationController;

/*
| Fortify's routes, as the features of config/fortify.php register them
| (vendor/laravel/fortify/routes/routes.php, Fortify 1.43), with two changes
| of task 12 (App\Providers\FortifyServiceProvider calls Fortify::ignoreRoutes()):
|
| - No recovery code routes: Fortify's codes (`GET /user/two-factor-recovery-codes`
|   read them again at any time, `POST` made new ones) are replaced by our own,
|   shown once and stored as a hash (App\Mfa\RecoveryCodes, routes/web.php).
| - The answer to the TOTP challenge of the sign-in (`two-factor.login.store`)
|   is our own action: it checks a recovery code against RecoveryCodes and
|   records the second factor of the session (SessionAuthContext).
|
| Loaded in the `web` group (App\Runtime\RoleBoot), central role only.
| The routes that change a second factor are marked audited: their events
| are logged by App\Mfa\SecondFactorEvents (task 12).
| The QR code and the key of a new app come from TotpSetupController: they
| show the secret being set up (a pending one replaces the confirmed app only
| once confirmed), never the confirmed one (review round 1, I1).
| One more change (task 16): `passkey.destroy` is our PasskeyDeleteController, which
| deletes through LoginMethodGuard (an account keeps one way to sign in) and is
| listed here, not re-registered after Fortify's, because the file replaces
| Fortify's routes and `route:cache` keeps what is registered last.
| Names, paths and middleware are Fortify's; RequireConfirmation and
| EnsureMfaSatisfied find these routes by name.
*/

Route::get('login', [AuthenticatedSessionController::class, 'create'])->middleware('guest:web')->name('login');
Route::post('login', [AuthenticatedSessionController::class, 'store'])->middleware(['guest:web', 'throttle:login'])->name('login.store');
Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])->middleware('auth:web')->name('logout');

Route::get('user/confirm-password', [ConfirmablePasswordController::class, 'show'])->middleware('auth:web')->name('password.confirm');
Route::get('user/confirmed-password-status', [ConfirmedPasswordStatusController::class, 'show'])->middleware('auth:web')->name('password.confirmation');
// Switched off (issue 288): Fortify's store looks the account up by a column `login` this app does not have, so it
// answered 500 to everyone, and ConfirmationProof replaced the confirmation of the whole session. The name stays for
// the references to it (the body limit, Fortify's own redirect); the answer is 404.
Route::post('user/confirm-password', fn () => abort(404))->middleware('auth:web')->name('password.confirm.store');

Route::get('two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'create'])->middleware('guest:web')->name('two-factor.login');
Route::post('two-factor-challenge', TwoFactorChallengeController::class)->middleware(['guest:web', 'throttle:two-factor'])->name('two-factor.login.store');

Route::post('user/two-factor-authentication', [TwoFactorAuthenticationController::class, 'store'])->middleware('auth:web')->defaults('audited', true)->name('two-factor.enable');
Route::post('user/confirmed-two-factor-authentication', [ConfirmedTwoFactorAuthenticationController::class, 'store'])->middleware('auth:web')->defaults('audited', true)->name('two-factor.confirm');
Route::delete('user/two-factor-authentication', [TwoFactorAuthenticationController::class, 'destroy'])->middleware('auth:web')->defaults('audited', true)->name('two-factor.disable');
Route::get('user/two-factor-qr-code', [TotpSetupController::class, 'qrCode'])->middleware('auth:web')->name('two-factor.qr-code');
Route::get('user/two-factor-secret-key', [TotpSetupController::class, 'secretKey'])->middleware('auth:web')->name('two-factor.secret-key');

Route::get('passkeys/login/options', [PasskeyLoginController::class, 'index'])->middleware(['guest:web', 'throttle:passkeys'])->name('passkey.login-options');
Route::post('passkeys/login', [PasskeyLoginController::class, 'store'])->middleware(['guest:web', 'throttle:passkeys'])->name('passkey.login');
Route::get('passkeys/confirm/options', [PasskeyConfirmationController::class, 'index'])->middleware(['auth:web', 'throttle:passkeys'])->name('passkey.confirm-options');
Route::post('passkeys/confirm', [PasskeyConfirmationController::class, 'store'])->middleware(['auth:web', 'throttle:passkeys'])->name('passkey.confirm');
Route::get('user/passkeys/options', [PasskeyRegistrationController::class, 'index'])->middleware(['auth:web', 'throttle:passkeys'])->name('passkey.registration-options');
Route::post('user/passkeys', [PasskeyRegistrationController::class, 'store'])->middleware(['auth:web', 'throttle:passkeys'])->defaults('audited', true)->name('passkey.store');
Route::delete('user/passkeys/{passkey}', [PasskeyDeleteController::class, 'destroy'])->middleware('auth:web')->defaults('audited', true)->name('passkey.destroy');
