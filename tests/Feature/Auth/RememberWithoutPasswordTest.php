<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Mfa\SignInEpoch;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/*
| "Keep me signed in" for an account without a password (a passkey account). The framework recalls nobody without a
| password hash; App\Identity\HostSessionGuard does, with the same cookie: it names the account, its remember token and
| a keyed hash of the password hash, of the empty text where there is none.
*/

/** An account with a remember token, with or without a password. */
function rememberedAccount(bool $password): User
{
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim', ...($password ? [] : ['password' => null])]);
    $user->forceFill(['remember_token' => Str::random(60)])->save();

    return $user->fresh();
}

function keyedHash(?string $password): string
{
    return Auth::guard('web')->hashPasswordForCookie($password);
}

/** A new browser that holds only the "remember me" cookie $value opens the account page. */
function comeBackWith(string $value)
{
    Auth::forgetGuards();
    session()->flush();

    return test()->withCookie(Auth::guard('web')->getRecallerName(), $value)->get('/account');
}

it('signs a passkey account in again from its "remember me"', function () {
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim', 'password' => null]);
    $passkey = registerPasskeyFor($user);
    Auth::logout();
    session()->flush();
    $name = Auth::guard('web')->getRecallerName();
    $options = $this->getJson(route('passkey.login-options'))->assertOk()->json('options');
    $chosen = $this->postJson(route('passkey.login'), ['credential' => $passkey->assert($options), 'remember' => true])
        ->assertSuccessful()->getCookie($name)?->getValue();
    expect($chosen)->not->toBeNull();

    // Recalled, and no factor proven by the cookie: the account's passkey is asked for.
    comeBackWith((string) $chosen)->assertRedirect(route('mfa.challenge'));

    expect(Auth::guard('web')->id())->toBe($user->id)->and(Auth::guard('web')->viaRemember())->toBeTrue();
});

it('takes the right cookie, with a password and without', function (bool $password) {
    $user = rememberedAccount($password);

    comeBackWith($user->id.'|'.$user->getRememberToken().'|'.keyedHash($user->password))->assertOk();

    expect(Auth::guard('web')->viaRemember())->toBeTrue();
})->with(['with a password' => true, 'without' => false]);

it('refuses every other cookie', function (bool $password, Closure $value) {
    $user = rememberedAccount($password);

    comeBackWith($value($user))->assertRedirect(route('login'));

    expect(Auth::guard('web')->check())->toBeFalse();
})->with([
    'password account, empty hash' => [true, fn (User $u) => $u->id.'|'.$u->getRememberToken().'|'],
    'password account, hash of the empty text' => [true, fn (User $u) => $u->id.'|'.$u->getRememberToken().'|'.keyedHash(null)],
    'password account, no hash at all' => [true, fn (User $u) => $u->id.'|'.$u->getRememberToken()],
    'without password, empty hash' => [false, fn (User $u) => $u->id.'|'.$u->getRememberToken().'|'],
    'without password, hash of a password it had' => [false, fn (User $u) => $u->id.'|'.$u->getRememberToken().'|'.keyedHash('$2y$04$anOldPasswordHash')],
    'without password, another token' => [false, fn (User $u) => $u->id.'|'.Str::random(60).'|'.keyedHash(null)],
    'without password, no token' => [false, fn (User $u) => $u->id.'||'.keyedHash(null)],
]);

it('refuses the cookie of the time with a password once it is removed', function () {
    $user = rememberedAccount(true);
    $old = $user->id.'|'.$user->getRememberToken().'|'.keyedHash($user->password);
    $user->forceFill(['password' => null])->save();

    comeBackWith($old)->assertRedirect(route('login'));
});

it('ends with whatever ends the sign-ins, and with a lock', function (Closure $change) {
    $user = rememberedAccount(false);
    $cookie = $user->id.'|'.$user->getRememberToken().'|'.keyedHash(null);
    $change($user);

    comeBackWith($cookie)->assertRedirect(route('login'));
})->with([
    'sign-ins ended' => [fn (User $user) => SignInEpoch::raise($user)],
    'locked' => [fn (User $user) => $user->forceFill(['locked_at' => now()])->save()],
]);
