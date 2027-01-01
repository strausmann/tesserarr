<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\User;
use App\Session\BackgroundRequest;
use Illuminate\Auth\SessionGuard;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

/*
| What the browser holds after a session ended or got a new id (ADR-0043): the answer may be lost or late, the next
| request still carries the old id.
*/

beforeEach(function () {
    useSessionStorage();
});

/**
 * One request of a browser holding the session cookie $id, answered by a process of its own: no session store and no
 * signed-in user left from the request before.
 *
 * @param  array<string, string>  $headers
 * @param  array<string, mixed>  $data
 * @param  array<string, string>  $cookies  further cookies
 */
function fromBrowser(?string $id, string $method, string $uri, array $headers = [], array $data = [], array $cookies = []): TestResponse
{
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    Auth::forgetGuards();
    // Octane starts every request with an empty jar.
    app('cookie')->flushQueuedCookies();
    $test = test()->target;
    (fn () => [$this->defaultCookies, $this->unencryptedCookies, $this->defaultHeaders] = [[], [], []])->call($test);
    if ($id !== null) {
        $test->withCookie((string) config('session.cookie'), $id);
    }
    foreach ($cookies as $name => $value) {
        $test->withCookie($name, $value);
    }
    $test->withCredentials();

    return str_contains($headers['Accept'] ?? '', 'json')
        ? $test->json($method, $uri, $data, $headers)
        : $test->call($method, $uri, $data, server: (fn () => $this->transformHeadersToServerVars($headers))->call($test), cookies: (fn () => $this->prepareCookiesForRequest())->call($test));
}

/** The cookie $name of an answer, null when it sets none. */
function answered(TestResponse $response, string $name): ?Cookie
{
    return $response->getCookie($name, $name !== 'XSRF-TOKEN');
}

function sessionOf(TestResponse $response): ?string
{
    return answered($response, (string) config('session.cookie'))?->getValue();
}

const JSON_HEADERS = ['Accept' => 'application/json', 'X-Requested-With' => 'tesserarr'];

/**
 * A browser signed in as $user with "remember me".
 *
 * @return array{session: string, remember: array<string, string>}
 */
function signedInBrowser(User $user): array
{
    $signIn = fromBrowser(null, 'POST', '/login', data: ['login' => $user->username, 'password' => 'password', 'remember' => 'on'])->assertRedirect();
    /** @var SessionGuard $guard */
    $guard = Auth::guard('web');
    $remember = $guard->getRecallerName();

    return ['session' => (string) sessionOf($signIn), 'remember' => [$remember => (string) answered($signIn, $remember)?->getValue()]];
}

/** Another request gave the session a new id; its answer is not with the browser yet. */
function idChanged(string $id): string
{
    $store = loadedSession($id);
    $store->migrate(true);
    $store->save();

    return $store->getId();
}

it('gives a page load with the id of an ended session a new one at once', function () {
    $old = savedSession(['a' => 1]);
    idChanged($old);

    $page = fromBrowser($old, 'GET', '/login')->assertOk();

    expect(sessionOf($page))->not->toBeNull()->not->toBe($old)
        ->and(answered($page, 'XSRF-TOKEN'))->not->toBeNull()
        ->and(loadedSession((string) sessionOf($page))->get('a'))->toBeNull()
        ->and(DB::table('sessions')->where('id', $old)->exists())->toBeFalse();
});

it('signs in at once after the answer of a sign-in, sign-out or new id was lost', function (string $lost) {
    $user = User::factory()->create(['username' => 'sam']);
    $old = match ($lost) {
        'sign-in' => (string) sessionOf(fromBrowser(null, 'GET', '/login')),
        default => signedInBrowser($user)['session'],
    };
    // The request whose answer the browser never gets.
    match ($lost) {
        'sign-in' => fromBrowser($old, 'POST', '/login', data: ['login' => 'sam', 'password' => 'password'])->assertRedirect(),
        'sign-out' => fromBrowser($old, 'POST', '/logout')->assertRedirect(),
        'new id' => idChanged($old),
    };

    $page = fromBrowser($old, 'GET', '/login')->assertOk();
    // A cookie under a new id, with the token the form needs (the test runner itself checks no token).
    expect(sessionOf($page))->not->toBeNull()->not->toBe($old)->and(answered($page, 'XSRF-TOKEN'))->not->toBeNull();
    $signIn = fromBrowser(sessionOf($page), 'POST', '/login', data: ['login' => 'sam', 'password' => 'password'])->assertRedirect();

    expect(fromBrowser(sessionOf($signIn), 'GET', '/api/v1/app/me', JSON_HEADERS)->json('id'))->not->toBeNull();
})->with(['sign-in', 'sign-out', 'new id']);

it('names a new token with the refusal of a sign-in sent with an ended id', function () {
    $old = savedSession(['a' => 1]);
    idChanged($old);

    $signIn = fromBrowser($old, 'POST', '/login', data: ['login' => 'nobody', 'password' => 'wrong']);

    expect(sessionOf($signIn))->not->toBeNull()->not->toBe($old)
        ->and(answered($signIn, 'XSRF-TOKEN'))->not->toBeNull();
});

it('answers a background request with the id of a session that just ended with 409 and does nothing', function (string $method, string $uri, array $headers, bool $remember) {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    idChanged($browser['session']);
    $rows = DB::table('sessions')->count();
    DB::enableQueryLog();

    $answer = fromBrowser($browser['session'], $method, $uri, $headers, cookies: $remember ? $browser['remember'] : []);

    $answer->assertStatus(409)
        ->assertHeader(BackgroundRequest::HEADER, 'replaced')
        ->assertJson(['error' => 'session_replaced']);
    expect($answer->headers->getCookies())->toBe([])
        ->and(Auth::guard('web')->hasUser())->toBeFalse()
        ->and(DB::table('sessions')->count())->toBe($rows)
        ->and(collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], '"users"')))->toHaveCount(0);
})->with([
    'the session API' => ['GET', '/api/v1/app/me', JSON_HEADERS],
    'a partial reload' => ['GET', '/dashboard', ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Dashboard', 'X-Inertia-Partial-Data' => 'stats']],
    'broadcasting/auth' => ['POST', '/broadcasting/auth', JSON_HEADERS],
])->with([true, false]);

it('says in the language of the browser that nothing happened', function () {
    $old = savedSession(['a' => 1]);
    idChanged($old);

    fromBrowser($old, 'GET', '/api/v1/app/me', JSON_HEADERS + ['Accept-Language' => 'de'])
        ->assertStatus(409)
        ->assertJsonPath('message', __('session.replaced', [], 'de'));
});

it('treats a background request with an id that ended a while ago like any other without a session', function () {
    $old = savedSession(['a' => 1]);
    idChanged($old);
    $this->travel(61)->seconds();

    fromBrowser($old, 'GET', '/api/v1/app/me', JSON_HEADERS)->assertUnauthorized();
});

it('does not take a session that the schedule only pruned for one that just ended', function () {
    $id = signedInBrowser(User::factory()->create())['session'];
    $this->travel((int) config('session.lifetime') + 1)->minutes();
    $prune = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'session-prune-expired');
    $prune->run(app());
    expect(DB::table('sessions')->where('id', $id)->exists())->toBeFalse();

    fromBrowser($id, 'GET', '/api/v1/app/me', JSON_HEADERS)->assertUnauthorized()->assertHeaderMissing(BackgroundRequest::HEADER);
});

it('refuses a body above the limit for its size, also with the id of an ended session', function () {
    $old = savedSession(['a' => 1]);
    idChanged($old);

    fromBrowser($old, 'POST', '/broadcasting/auth', JSON_HEADERS, ['channel_name' => str_repeat('a', 70_000)])
        ->assertStatus(413)
        ->assertHeaderMissing(BackgroundRequest::HEADER);
});

it('tells a background request from what a person starts from', function (string $method, string $uri, array $headers, bool $background) {
    $request = Request::create($uri, $method);
    $request->headers->add($headers);
    $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));

    expect(BackgroundRequest::is($request))->toBe($background);
})->with([
    'a page load' => ['GET', '/dashboard', [], false],
    'an Inertia visit' => ['GET', '/dashboard', ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'], false],
    'an Inertia form' => ['POST', '/login', ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'], false],
    'a partial reload' => ['GET', '/dashboard', ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Dashboard'], true],
    'the session API' => ['GET', '/api/v1/app/me', ['Accept' => 'application/json'], true],
    'broadcasting/auth' => ['POST', '/broadcasting/auth', ['Accept' => 'application/json'], true],
    'the passkey sign-in, options' => ['GET', '/passkeys/login/options', ['Accept' => 'application/json'], false],
    'the passkey sign-in' => ['POST', '/passkeys/login', ['Accept' => 'application/json'], false],
]);

it('sends the cookies of a background request only when the id or the token changed', function () {
    $user = User::factory()->create();
    $id = signedInBrowser($user)['session'];
    $page = fromBrowser($id, 'GET', '/account')->assertOk();
    $expires = answered($page, (string) config('session.cookie'))?->getExpiresTime();

    $poll = fromBrowser($id, 'GET', '/api/v1/app/me', JSON_HEADERS)->assertOk();

    expect(sessionOf($page))->toBe($id)
        ->and(answered($page, 'XSRF-TOKEN'))->not->toBeNull()
        // Two lifetimes: the browser keeps it until a background request sends the next one.
        ->and($expires)->toBeGreaterThan(now()->addMinutes(2 * (int) config('session.lifetime') - 1)->getTimestamp())
        ->and($poll->headers->getCookies())->toBe([]);
});

it('keeps a page that only reloads signed in as long as the session lives', function () {
    $lifetime = (int) config('session.lifetime');
    $id = signedInBrowser(User::factory()->create())['session'];
    $page = fromBrowser($id, 'GET', '/account')->assertOk();
    $keptUntil = answered($page, (string) config('session.cookie'))?->getExpiresTime();

    // Polls, each within the lifetime, for five lifetimes.
    for ($poll = 1; $poll <= 10; $poll++) {
        $this->travel(intdiv($lifetime, 2))->minutes();
        expect(now()->getTimestamp())->toBeLessThan($keptUntil);
        $answer = fromBrowser($id, 'GET', '/api/v1/app/me', JSON_HEADERS)->assertOk();
        $sent = answered($answer, (string) config('session.cookie'));
        if ($sent !== null) {
            expect($sent->getValue())->toBe($id)->and(answered($answer, 'XSRF-TOKEN'))->not->toBeNull();
            $keptUntil = $sent->getExpiresTime();
        }
        // Never less than what the server still accepts.
        expect($keptUntil)->toBeGreaterThanOrEqual(now()->addMinutes($lifetime)->getTimestamp() - 1);
    }
});

it('keeps the page to go back to only up to 2 KiB', function () {
    $id = signedInBrowser(User::factory()->create())['session'];
    fromBrowser($id, 'GET', '/account?short=1')->assertOk();

    fromBrowser($id, 'GET', '/account?long='.str_repeat('a', 2100))->assertOk();

    expect(loadedSession($id)->previousUrl())->toEndWith('/account?short=1');
});
