<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Tests\Support\Passkeys\VirtualAuthenticator;

/*
| The way back of an operator whose stored factor is one they no longer have,
| for instance after a restore (ADR-0029, ADR-0034): a recovery invitation
| redeemed with a new passkey, after which the old factor can be replaced.
*/

beforeEach(fn () => $this->withoutVite());

it('lets an operator who lost the app and the codes back in with a new passkey, and set the factor up again', function () {
    $user = User::factory()->operator()->create(['password' => 'correct-horse-battery']);
    $lost = withConfirmedTotp($user);

    Artisan::call('tesserarr:invite:recovery', ['--id' => (string) $user->id]);
    preg_match('/#([A-Za-z0-9_-]{43})/', Artisan::output(), $match);
    $this->post(route('invite.reserve'), ['token' => $match[1]])->assertRedirect();
    $id = (int) DB::table('invitations')->value('id');

    $authenticator = new VirtualAuthenticator;
    $options = $this->getJson(route('invite.passkey-options', $id))->assertOk()->json('options');
    $this->postJson(route('invite.passkey', $id), ['name' => 'New key', 'credential' => $authenticator->register($options)])->assertOk();
    $this->get('/account')->assertOk();

    // The old app goes, proven with the new passkey.
    $confirm = function (string $action) use ($authenticator): TestResponse {
        $options = $this->getJson("/confirmation/{$action}/passkey/options")->assertOk()->json('options');

        return $this->postJson("/confirmation/{$action}/passkey", ['credential' => $authenticator->assert($options)]);
    };
    $confirm('remove_totp')->assertOk();
    $this->deleteJson(route('two-factor.disable'))->assertSuccessful();
    expect($user->refresh()->two_factor_secret)->toBeNull();

    // And a new one is set up.
    $confirm('setup_totp')->assertOk();
    $this->postJson(route('two-factor.enable'))->assertSuccessful();
    $secret = (string) $this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey');
    $this->postJson(route('two-factor.confirm'), ['code' => totpCode($secret)])->assertSuccessful();

    expect($user->refresh()->two_factor_confirmed_at)->not->toBeNull()
        ->and($secret)->not->toBe($lost);
});

it('switches passkey sign-in on with the invitation, so an operator with an old app gets in', function () {
    $user = User::factory()->operator()->create(['password' => 'correct-horse-battery']);
    withConfirmedTotp($user);
    app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Passkey), false, Actor::console());

    Artisan::call('tesserarr:invite:recovery', ['--id' => (string) $user->id, '--enable-passkey' => true]);
    $output = Artisan::output();
    expect($output)->toContain('The sign-in with a passkey is switched on.');
    preg_match('/#([A-Za-z0-9_-]{43})/', $output, $match);
    $this->post(route('invite.reserve'), ['token' => $match[1]])->assertRedirect();
    $id = (int) DB::table('invitations')->value('id');

    $authenticator = new VirtualAuthenticator;
    $options = $this->getJson(route('invite.passkey-options', $id))->assertOk()->json('options');
    $this->postJson(route('invite.passkey', $id), ['name' => 'New key', 'credential' => $authenticator->register($options)])->assertOk();

    $this->get('/account')->assertOk();
});

it('cannot be finished with a password: the lost factor is still asked for', function () {
    $user = User::factory()->operator()->create(['password' => 'correct-horse-battery']);
    withConfirmedTotp($user);

    Artisan::call('tesserarr:invite:recovery', ['--id' => (string) $user->id]);
    preg_match('/#([A-Za-z0-9_-]{43})/', Artisan::output(), $match);
    $this->post(route('invite.reserve'), ['token' => $match[1]])->assertRedirect();
    $id = (int) DB::table('invitations')->value('id');
    $password = 'another-horse-battery';
    $this->post(route('invite.password', $id), ['password' => $password, 'password_confirmation' => $password, 'second_factor_acknowledged' => true])
        ->assertRedirect(route('home'));

    $this->get('/account')->assertRedirect(route('mfa.challenge'));
});
