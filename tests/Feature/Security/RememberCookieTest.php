<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\HostSessionGuard;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/*
| "Remember me" over https travels in a `__Host-` cookie, like the session: only this host can set it. A cookie of
| the former name is not read any more and is removed. Over plain http nothing changes.
*/

beforeEach(function () {
    config(['session.secure' => true]);
});

function webGuard(): HostSessionGuard
{
    $guard = Auth::guard('web');
    assert($guard instanceof HostSessionGuard);

    return $guard;
}

/** What "remember me" puts into its cookie. */
function rememberValueOf(User $user): string
{
    $user->forceFill(['remember_token' => Str::random(60)])->save();

    return $user->id.'|'.$user->remember_token.'|'.webGuard()->hashPasswordForCookie($user->getAuthPassword());
}

it('names the cookie with __Host- over https and as the framework does over http', function (?bool $secure, string $start) {
    config(['session.secure' => $secure]);

    expect(webGuard()->getRecallerName())->toStartWith($start)
        // The key in the session keeps the name it always had: nobody is signed out by the guard alone.
        ->and(webGuard()->getName())->toStartWith('login_web_')
        ->and(webGuard()->getName())->toBe('login_web_'.sha1(SessionGuard::class));
})->with([
    'https' => [true, '__Host-remember_web_'],
    'http' => [null, 'remember_web_'],
]);

it('sends the new cookie at a sign-in with "remember me", Secure, for the whole site and no domain', function () {
    $user = User::factory()->create();

    $response = $this->post('https://localhost/login', ['login' => $user->username, 'password' => 'password', 'remember' => 'on']);
    $cookie = $response->getCookie(webGuard()->getRecallerName(), false);

    expect($cookie)->not->toBeNull()
        ->and($cookie->getName())->toStartWith('__Host-')
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->getPath())->toBe('/')
        ->and($cookie->getDomain())->toBeNull();
});

it('signs in with the new cookie, and not with one of the former name, which it removes', function () {
    $user = User::factory()->create();
    $value = rememberValueOf($user);

    $old = $this->withCookie(webGuard()->plainRecallerName(), $value)->get('https://localhost/account');
    $old->assertRedirect('https://localhost/login')->assertCookieExpired(webGuard()->plainRecallerName());
    expect(Auth::guard('web')->check())->toBeFalse();

    app('auth')->forgetGuards();
    $this->defaultCookies = [];
    $this->withCookie(webGuard()->getRecallerName(), $value)->get('https://localhost/account')->assertOk();
    expect(Auth::guard('web')->id())->toBe($user->id);
});

it('removes the new cookie at sign-out', function () {
    $user = User::factory()->create();

    $this->withCookie(webGuard()->getRecallerName(), rememberValueOf($user))
        ->post('https://localhost/logout')
        ->assertCookieExpired(webGuard()->getRecallerName());
});

it('refuses the new cookie once the sign-ins of the account were ended', function () {
    $user = User::factory()->create();
    $value = rememberValueOf($user);
    // What a factor reset does (App\Mfa\FactorReset): a new epoch and no "remember me" token.
    $user->forceFill(['remember_token' => null, 'sign_in_epoch' => $user->sign_in_epoch + 1])->save();

    $this->withCookie(webGuard()->getRecallerName(), $value)->get('https://localhost/account')->assertRedirect();

    expect(Auth::guard('web')->check())->toBeFalse();
});
