<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\ConfirmTwoFactorWithPendingSecret;
use App\Mfa\FactorReset;
use App\Mfa\SignInEpoch;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/*
| An operator reset leaves nothing of a set-up that was begun but not confirmed (S2): neither the first secret that
| waits in `two_factor_secret`, nor an open link intent; and the old session cannot confirm what it began, even when its
| request was already past the middleware (it checks the sign-in epoch under the account row).
*/

/** An account with a passkey that began its first app: the secret waits unconfirmed in `two_factor_secret`. */
function accountWithBegunFirstApp(): array
{
    $sam = User::factory()->create();
    registerPasskeyFor($sam);
    $plain = app(Google2FA::class)->generateSecretKey();
    DB::table('users')->where('id', $sam->id)->update(['two_factor_secret' => encrypt($plain), 'two_factor_confirmed_at' => null]);

    return [$sam, $plain];
}

it('leaves no unconfirmed first secret after a passkey reset or a full reset', function (string $factor) {
    $operator = User::factory()->operator()->create();
    [$sam] = accountWithBegunFirstApp();
    $passkey = (int) $sam->passkeys()->value('id');

    app(FactorReset::class)->reset($operator, User::query()->findOrFail($sam->id), $factor, $factor === 'passkey' ? $passkey : null);

    $row = DB::table('users')->where('id', $sam->id)->first(['two_factor_secret', 'two_factor_confirmed_at']);
    expect($row->two_factor_secret)->toBeNull()->and($row->two_factor_confirmed_at)->toBeNull();
})->with(['passkey', 'all']);

it('keeps a confirmed app when a passkey is reset', function () {
    $operator = User::factory()->operator()->create();
    $sam = User::factory()->create();
    withConfirmedTotp($sam);
    registerPasskeyFor($sam);

    app(FactorReset::class)->reset($operator, User::query()->findOrFail($sam->id), 'passkey', (int) $sam->passkeys()->value('id'));

    expect(DB::table('users')->where('id', $sam->id)->value('two_factor_confirmed_at'))->not->toBeNull();
});

it('refuses the confirmation from a session that the reset ended, and stores no factor', function () {
    $operator = User::factory()->operator()->create();
    [$sam, $plain] = accountWithBegunFirstApp();
    $stale = User::query()->findOrFail($sam->id);
    $session = new Store('old', new ArraySessionHandler(120));
    $session->start();
    SignInEpoch::remember($session, $sam);
    $code = app(Google2FA::class)->getCurrentOtp($plain);

    // The reset ends in the epoch going up; the secret goes with it, so put it back to show the epoch check alone.
    app(FactorReset::class)->reset($operator, User::query()->findOrFail($sam->id), 'passkey', (int) $sam->passkeys()->value('id'));
    DB::table('users')->where('id', $sam->id)->update(['two_factor_secret' => encrypt($plain)]);

    $request = Request::create('/user/confirmed-two-factor-authentication', 'POST');
    $request->setLaravelSession($session);
    app()->instance('request', $request);
    $this->actingAs($stale);

    expect(fn () => app(ConfirmTwoFactorWithPendingSecret::class)($stale, $code))->toThrow(AuthenticationException::class);

    expect(DB::table('users')->where('id', $sam->id)->value('two_factor_confirmed_at'))->toBeNull();
});

it('closes the open link intents of the account with the reset', function () {
    $operator = User::factory()->operator()->create();
    [$sam] = accountWithBegunFirstApp();
    $provider = oidcProvider('home');
    DB::table('link_intents')->insert([
        'user_id' => $sam->id, 'session_id_hash' => hash('sha256', 'old'), 'token_hash' => hash('sha256', 'tok'),
        'target_method' => 'oidc', 'target_provider_id' => $provider->id, 'expires_at' => now()->addMinutes(5),
    ]);

    app(FactorReset::class)->reset($operator, User::query()->findOrFail($sam->id), 'passkey', (int) $sam->passkeys()->value('id'));

    expect(DB::table('link_intents')->where('user_id', $sam->id)->whereNull('used_at')->count())->toBe(0);
});
