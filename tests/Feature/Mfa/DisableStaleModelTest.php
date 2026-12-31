<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Mfa\ConfirmTwoFactorWithPendingSecret;
use App\Mfa\DisableTwoFactorWithPendingSecret;
use App\Mfa\EnableTwoFactorWithoutFortifyCodes;
use App\Mfa\RecoveryCodes;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

/*
| What the removal of the authenticator app does follows the locked, fresh row, not the model loaded before the lock
| (#210, S1): the audit entry and the recovery codes are the follow-up of a removal that really happened.
*/

function removalEntries(User $user): int
{
    return AuditEntry::query()->where('action', AuditAction::TotpRemoved->value)->where('subject_id', $user->id)->count();
}

it('removes the app, writes the entry and forgets the codes although the loaded model has no app', function () {
    $sam = User::factory()->create();
    $stale = User::query()->findOrFail($sam->id);
    expect($stale->two_factor_secret)->toBeNull();
    withConfirmedTotp($sam);
    app(RecoveryCodes::class)->regenerate($sam, 'totp', 'totp');

    app(DisableTwoFactorWithPendingSecret::class)($stale);

    expect(DB::table('users')->where('id', $sam->id)->value('two_factor_secret'))->toBeNull()
        ->and(removalEntries($sam))->toBe(1)
        ->and(app(RecoveryCodes::class)->exists($sam))->toBeFalse();
});

it('raises no event and writes no entry when the row has nothing although the loaded model shows an app', function () {
    $sam = User::factory()->create();
    withConfirmedTotp($sam);
    $stale = User::query()->findOrFail($sam->id);
    // Another request removed it between the load and the lock.
    DB::table('users')->where('id', $sam->id)->update(['two_factor_secret' => null, 'two_factor_pending_secret' => null, 'two_factor_confirmed_at' => null]);

    app(DisableTwoFactorWithPendingSecret::class)($stale);

    expect(removalEntries($sam))->toBe(0);
});

it('does not bring back an app that a reset removed after the account was loaded with its setup secret', function () {
    $sam = User::factory()->create();
    $plain = app(Google2FA::class)->generateSecretKey();
    $pending = encrypt($plain);
    DB::table('users')->where('id', $sam->id)->update(['two_factor_pending_secret' => $pending]);
    session()->put(EnableTwoFactorWithoutFortifyCodes::BEGUN, hash('sha256', $pending));
    $stale = User::query()->findOrFail($sam->id);
    // A reset cleared the row after the load.
    DB::table('users')->where('id', $sam->id)->update(['two_factor_pending_secret' => null]);
    $code = app(Google2FA::class)->getCurrentOtp($plain);

    expect(fn () => app(ConfirmTwoFactorWithPendingSecret::class)($stale, $code))->toThrow(ValidationException::class);

    expect(DB::table('users')->where('id', $sam->id)->value('two_factor_confirmed_at'))->toBeNull()
        ->and(DB::table('users')->where('id', $sam->id)->value('two_factor_secret'))->toBeNull();
});

it('encrypts the secret again with the current key when the app is confirmed', function () {
    // A set-up begun before a change of APP_KEY keeps its old ciphertext until it is confirmed; confirming moves it under
    // the key of today, so the confirmation date says which key holds the secret (docs: when an old key may leave).
    $sam = User::factory()->create();
    $plain = app(Google2FA::class)->generateSecretKey();
    $pending = encrypt($plain);
    DB::table('users')->where('id', $sam->id)->update(['two_factor_pending_secret' => $pending]);
    session()->put(EnableTwoFactorWithoutFortifyCodes::BEGUN, hash('sha256', $pending));

    app(ConfirmTwoFactorWithPendingSecret::class)(User::query()->findOrFail($sam->id), app(Google2FA::class)->getCurrentOtp($plain));

    $stored = DB::table('users')->where('id', $sam->id)->value('two_factor_secret');
    expect($stored)->not->toBe($pending)
        ->and(decrypt($stored))->toBe($plain)
        ->and(DB::table('users')->where('id', $sam->id)->value('two_factor_pending_secret'))->toBeNull();
});
