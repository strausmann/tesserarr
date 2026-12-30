<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\User;
use Illuminate\Testing\TestResponse;

/*
| Back after signing out must not show what was on the screen before: pages of a signed-in account are encrypted in
| the browser history and no copy of them is stored, and every page without an account, and the first one of an
| account, tells the browser to drop the key. Over plain http the browser cannot encrypt (the client does the rest,
| resources/js/lib/history-guard.ts).
*/

/** @return array<string, mixed> */
function pageOf(TestResponse $response): array
{
    return $response->viewData('page');
}

it('encrypts the history of a signed-in page where the browser can', function (string $url, bool $secureCookie) {
    config(['session.secure' => $secureCookie ?: null]);

    $response = $this->actingAs(User::factory()->operator()->create())->get($url.'/account')->assertOk();

    expect(pageOf($response)['encryptHistory'] ?? false)->toBeTrue();
})->with([
    'https' => ['https://localhost', false],
    'localhost' => ['http://localhost', false],
    'an https installation behind a proxy' => ['http://localhost', true],
]);

it('asks no encryption the browser cannot do over plain http, which would stop every visit', function () {
    config(['tesserarr.trusted_hosts' => ['tesserarr.example.org']]);

    $response = $this->actingAs(User::factory()->operator()->create())->get('http://tesserarr.example.org/account')->assertOk();

    expect(pageOf($response))->not->toHaveKey('encryptHistory');
});

it('asks no encryption of a page without an account', function () {
    expect(pageOf($this->get('https://localhost/login')->assertOk()))->not->toHaveKey('encryptHistory');
});

it('drops the key on every page without an account', function () {
    expect(pageOf($this->get('/login'))['clearHistory'] ?? false)->toBeTrue()
        ->and(pageOf($this->get('/login'))['clearHistory'] ?? false)->toBeTrue();
});

it('drops the key on the first page of an account and keeps it on the next', function () {
    $this->actingAs(User::factory()->operator()->create());

    expect(pageOf($this->get('/account'))['clearHistory'] ?? false)->toBeTrue()
        ->and(pageOf($this->get('/account')))->not->toHaveKey('clearHistory');
});

it('drops the key when another account takes over the session', function () {
    [$first, $second] = User::factory()->operator()->count(2)->create()->all();
    $this->actingAs($first)->get('/account');

    expect(pageOf($this->actingAs($second)->get('/account'))['clearHistory'] ?? false)->toBeTrue();
});

it('drops the key after a sign-out, asked by the account or forced on it', function (Closure $end) {
    $user = User::factory()->operator()->create();
    $this->actingAs($user)->get('/account');
    $this->get('/account');

    $end($this, $user);

    app('auth')->forgetGuards();

    expect(pageOf($this->get('/login')->assertOk())['clearHistory'] ?? false)->toBeTrue();
})->with([
    'signing out' => [fn () => fn ($test) => $test->post('/logout')->assertRedirect()],
    'a lock' => [fn () => function ($test, User $user) {
        $user->forceFill(['locked_at' => now()])->save();
        $test->get('/account')->assertRedirect('/login');
    }],
]);

it('lets nobody keep a copy of a page of an account', function (array $headers) {
    $response = $this->actingAs(User::factory()->operator()->create())->get('/account', $headers);

    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('private'))->toBeTrue();
})->with([
    'the first load' => [[]],
    'a visit' => [['X-Inertia' => 'true', 'X-Inertia-Version' => 'x']],
]);
