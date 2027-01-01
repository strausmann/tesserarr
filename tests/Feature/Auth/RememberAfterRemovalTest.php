<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Identity\LoginMethod;
use App\Mfa\MfaEvidence;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/*
| Removing a passkey or the authenticator app ends every "remember me" of the account: the device that had it does
| not stay signed in by the cookie alone. The browser that removes keeps its own, where it had one.
*/

/** The account with a passkey, a confirmed app and the cookie another device holds. */
function accountWithAnotherDevice(bool $password): array
{
    $user = User::factory()->withRole(Roles::USER)->withTwoFactor()->create(['username' => 'kim', ...($password ? [] : ['password' => null])]);
    registerPasskeyFor($user);
    // Another way in, so that the app and the passkey may both go.
    if (! $password) {
        registerPasskeyFor($user);
    }
    Auth::forgetGuards();
    session()->flush();
    User::query()->whereKey($user->getKey())->update(['remember_token' => Str::random(60)]);
    $user = $user->fresh();
    $cookie = $user->id.'|'.$user->getRememberToken().'|'.Auth::guard('web')->hashPasswordForCookie($user->password);

    return [$user->fresh(), $cookie];
}

function removeFactor(User $user, string $factor, ?string $remembered)
{
    $name = Auth::guard('web')->getRecallerName();
    $test = test()->actingAs($user->fresh())->withSession(confirmedFor($user, $factor === 'app' ? SecurityAction::RemoveTotp : SecurityAction::RemovePasskey));
    if ($remembered !== null) {
        $test = $test->withCredentials()->withCookie($name, $remembered);
    }

    return $factor === 'app'
        ? $test->deleteJson(route('two-factor.disable'))
        : $test->deleteJson(route('passkey.destroy', $user->passkeys()->first()));
}

function otherDeviceComesBack(string $cookie)
{
    Auth::forgetGuards();
    session()->flush();

    return test()->withCookie(Auth::guard('web')->getRecallerName(), $cookie)->get('/account');
}

it('ends the "remember me" of another device', function (string $factor, bool $password) {
    [$user, $cookie] = accountWithAnotherDevice($password);
    $token = $user->getRememberToken();

    $response = removeFactor($user, $factor, null)->assertSuccessful();

    expect($user->fresh()?->getRememberToken())->not->toBe($token)
        ->and($response->getCookie(Auth::guard('web')->getRecallerName()))->toBeNull();
    otherDeviceComesBack($cookie)->assertRedirect(route('login'));
})->with(['passkey', 'app'], ['with a password' => true, 'without' => false]);

it('gives the browser that removes a new "remember me" where it had one', function (string $factor, bool $password) {
    [$user, $cookie] = accountWithAnotherDevice($password);
    $name = Auth::guard('web')->getRecallerName();

    $new = removeFactor($user, $factor, $cookie)->assertSuccessful()->getCookie($name)?->getValue();

    expect($new)->not->toBeNull()->not->toBe($cookie)
        ->and(explode('|', (string) $new)[1])->toBe($user->fresh()?->getRememberToken());
    otherDeviceComesBack((string) $new)->assertStatus(302)->assertRedirect(route('mfa.challenge'));
})->with(['passkey', 'app'], ['with a password' => true, 'without' => false]);

it('keeps the "remember me" where nothing was removed', function () {
    [$user] = accountWithAnotherDevice(true);
    $token = $user->getRememberToken();

    removeFactor($user, 'passkey', null);
    $other = User::factory()->withRole(Roles::USER)->create();
    registerPasskeyFor($other);
    User::query()->whereKey($user->getKey())->update(['remember_token' => $token]);

    test()->actingAs($user->fresh())->withSession(confirmedFor($user, SecurityAction::RemovePasskey))
        ->deleteJson(route('passkey.destroy', $other->passkeys()->first()))->assertNotFound();

    expect($user->fresh()?->getRememberToken())->toBe($token);
});

it('leaves the browser its cookie when the removal is refused', function (string $factor) {
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim', 'password' => null]);
    if ($factor === 'passkey') {
        // The only way in.
        $user->passkeys()->forceCreate(['user_id' => $user->id, 'name' => 'Key', 'credential_id' => 'b25seS1rZXk', 'credential' => []]);
    } else {
        // The only way left waits for an own factor: the app.
        $identity = $user->identities()->create(['method' => 'oidc', 'provider_key' => oidcProvider()->key(), 'subject' => 'linked', 'email' => null]);
        $identity->forceFill(['requires_own_factor' => true])->save();
        withConfirmedTotp($user);
    }
    User::query()->whereKey($user->getKey())->update(['remember_token' => Str::random(60)]);
    $user = $user->fresh();
    $name = Auth::guard('web')->getRecallerName();
    $cookie = $user->id.'|'.$user->getRememberToken().'|'.Auth::guard('web')->hashPasswordForCookie(null);
    $token = $user->getRememberToken();
    if ($factor === 'app') {
        $this->actingAs($user);
        SessionAuthContext::upstream($user, LoginMethod::Oidc, MfaEvidence::Proven, 'x', identityId: (int) $identity->id)->withSecondFactor()->store(session()->driver());
    }

    $response = removeFactor($user, $factor, $cookie)->assertStatus(422)->assertJson(['error' => 'last_login_method']);

    expect($response->getCookie($name))->toBeNull()
        ->and($user->fresh()?->getRememberToken())->toBe($token);
})->with(['passkey', 'app']);
