<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\FactorReset;
use App\Mfa\FactorResetRefused;
use App\Mfa\TotpSecrets;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
| The factor reset decides on the locked, fresh row of the account, not on the model the route loaded before the
| lock (#210). Each test loads the account, then changes the row in the database behind that model's back, as the
| owner's set-up does between route model binding and the lock of the reset.
*/

/** The row of $user, read from the database (the model may be stale). */
function secretsOf(User $user): object
{
    return DB::table('users')->where('id', $user->id)->first(['two_factor_secret', 'two_factor_pending_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
}

it('drops a pending secret that appeared after the account was loaded, in every reset mode', function (string $factor) {
    $operator = User::factory()->operator()->create();
    $sam = User::factory()->create();
    withConfirmedTotp($sam);
    registerPasskeyFor($sam);
    $passkey = (int) $sam->passkeys()->value('id');

    $stale = User::query()->findOrFail($sam->id);
    expect($stale->two_factor_pending_secret)->toBeNull();
    DB::table('users')->where('id', $sam->id)->update(['two_factor_pending_secret' => encrypt('SETUPSECRETDONTKEEP')]);

    app(FactorReset::class)->reset($operator, $stale, $factor, $factor === 'passkey' ? $passkey : null);

    expect(secretsOf($sam)->two_factor_pending_secret)->toBeNull();
})->with(['totp', 'passkey', 'all']);

it('revokes an app that was set up after the account was loaded', function () {
    $operator = User::factory()->operator()->create();
    $sam = User::factory()->create();
    registerPasskeyFor($sam);

    // Loaded with a passkey only; the owner confirms an app before the reset takes its lock.
    $stale = User::query()->findOrFail($sam->id);
    withConfirmedTotp(User::query()->findOrFail($sam->id));
    expect($stale->two_factor_secret)->toBeNull();

    // On the stale model the reset would say "not there" and leave the app standing.
    app(FactorReset::class)->reset($operator, $stale, 'totp');

    $row = secretsOf($sam);
    expect($row->two_factor_secret)->toBeNull()->and($row->two_factor_confirmed_at)->toBeNull();
});

it('still refuses a reset of an app that is not there, also on the fresh row', function () {
    $operator = User::factory()->operator()->create();
    $sam = User::factory()->create();
    registerPasskeyFor($sam);

    expect(fn () => app(FactorReset::class)->reset($operator, User::query()->findOrFail($sam->id), 'totp'))
        ->toThrow(FactorResetRefused::class);
});

it('revokes the app and a pending secret on the row, whatever the model in hand says', function () {
    $sam = User::factory()->create();
    withConfirmedTotp($sam);
    $stale = User::query()->findOrFail($sam->id);
    // The state moves on after the load: a pending secret appears next to the confirmed app.
    DB::table('users')->where('id', $sam->id)->update(['two_factor_pending_secret' => encrypt('NEXT')]);

    $had = TotpSecrets::revoke($stale);

    $row = secretsOf($sam);
    expect($had)->toBeTrue()
        ->and($row->two_factor_secret)->toBeNull()->and($row->two_factor_pending_secret)->toBeNull()
        ->and($row->two_factor_recovery_codes)->toBeNull()->and($row->two_factor_confirmed_at)->toBeNull()
        // The model in hand agrees with the row afterwards.
        ->and($stale->two_factor_secret)->toBeNull()->and($stale->two_factor_pending_secret)->toBeNull()
        ->and($stale->isDirty())->toBeFalse();
});

it('drops a pending secret on the row and leaves the confirmed app standing', function () {
    $sam = User::factory()->create();
    $secret = withConfirmedTotp($sam);
    $stale = User::query()->findOrFail($sam->id);
    DB::table('users')->where('id', $sam->id)->update(['two_factor_pending_secret' => encrypt('NEXT')]);

    TotpSecrets::dropPending($stale);

    $row = secretsOf($sam);
    expect($row->two_factor_pending_secret)->toBeNull()
        ->and(decrypt($row->two_factor_secret))->toBe($secret)
        ->and($row->two_factor_confirmed_at)->not->toBeNull()
        ->and($stale->two_factor_pending_secret)->toBeNull()
        ->and($stale->isDirty())->toBeFalse();
});
