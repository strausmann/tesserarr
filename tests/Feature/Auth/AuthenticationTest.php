<?php

declare(strict_types=1);

use App\Http\Throttle\AddressKey;
use App\Identity\LoginResolver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Features;
use Symfony\Component\HttpFoundation\Cookie;

uses(RefreshDatabase::class);

test('login screen can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'login' => $user->username,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('users with two factor enabled are redirected to two factor challenge', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $response = $this->post(route('login'), [
        'login' => $user->username,
        'password' => 'password',
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $response->assertSessionHas('login.id', $user->id);
    $this->assertGuest();
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), [
        'login' => $user->username,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $response->assertRedirect(route('home'));

    $this->assertGuest();
});

test('users are rate limited', function () {
    $user = User::factory()->create();

    // The key of the named limiter: md5 of its name and the limit's key,
    // which holds an HMAC of the name and one of the address, never either in plain text (task 11, ADR-0024).
    RateLimiter::increment(md5('login'.'name-address:'.LoginResolver::throttleKey($user->username).'|'.AddressKey::of('127.0.0.1')), amount: 5);

    $response = $this->post(route('login.store'), [
        'login' => $user->username,
        'password' => 'wrong-password',
    ]);

    $response->assertTooManyRequests();
});

function rememberCookie($response): ?Cookie
{
    foreach ($response->headers->getCookies() as $cookie) {
        if (str_starts_with($cookie->getName(), 'remember_web_')) {
            return $cookie;
        }
    }

    return null;
}

test('remember sets the remember-me cookie', function (string $value) {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'login' => $user->username,
        'password' => 'password',
        'remember' => $value,
    ]);

    $this->assertAuthenticated();
    expect(rememberCookie($response))->not->toBeNull();
})->with([
    '1' => ['1'],
    // what the ticked checkbox sends
    'on' => ['on'],
]);

test('a login without remember sets no remember-me cookie', function (array $remember) {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'login' => $user->username,
        'password' => 'password',
        ...$remember,
    ]);

    $this->assertAuthenticated();
    expect(rememberCookie($response))->toBeNull();
})->with([
    'field absent' => [[]],
    // what the checkbox used to send whether it was ticked or not
    'empty value' => [['remember' => '']],
]);

test('the username is matched in its stored form, whatever the case', function () {
    $user = User::factory()->create(['username' => 'alice']);

    $this->post(route('login.store'), ['login' => 'Alice', 'password' => 'password']);

    $this->assertAuthenticatedAs($user);
});

test('a locked account cannot sign in', function () {
    $user = User::factory()->create(['locked_at' => now()]);

    $this->post(route('login.store'), ['login' => $user->username, 'password' => 'password']);

    $this->assertGuest();
});

test('the contact address is no sign-in name', function () {
    $user = User::factory()->create(['email' => 'alice@example.org']);

    $this->post(route('login.store'), ['login' => 'alice@example.org', 'password' => 'password']);

    $this->assertGuest();
    expect($user->email)->toBe('alice@example.org');
});
