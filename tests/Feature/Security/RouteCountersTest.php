<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Throttle\AddressThrottle;
use App\Http\Throttle\RouteCounters;
use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

// Issue 288 (ADR-0024): `throttle:N,M` alone keys a signed-in person by the account only, so every route limited
// that way shared one counter. Every limited route now names its counter (its own route name, or the name of a
// group of routes that share a budget on purpose, RouteCounters::SHARED), and the table below holds what each
// route is limited by: a limit that is dropped, loosened or moved to another counter, and a route that gains one
// unlisted, make the test red. The routes are read as the router resolves them: groups unfolded, aliases and
// classes alike, `withoutMiddleware` applied.
//
// What this does not cover: limits that code applies itself with RateLimiter (the sign-in per account, the token
// path per address, the lock of the satellite routes): they are no route middleware.

/** Route => its throttle entries as resolved: "N,M,<counter>" or the name of a limiter. */
const LIMITS = [
    'login.store' => ['login'],
    'two-factor.login.store' => ['two-factor'],
    'passkey.login-options' => ['passkeys'],
    'passkey.login' => ['passkeys'],
    'passkey.registration-options' => ['passkeys'],
    'passkey.store' => ['passkeys'],
    'email.confirm' => ['10,1,email.confirm'],
    'invite.check' => ['10,1,invite-redeem'],
    'oidc.start' => ['oidc-start'],
    'oidc.callback' => ['oidc-callback'],
    'plex.start' => ['plex-start'],
    'plex.callback' => ['plex-callback'],
    'header.enter' => ['header-entry'],
    'header.invitation' => ['header-invitation'],
    'header.switch' => ['header-entry'],
    'invite.reserve' => ['invite-reserve'],
    'invite.password' => ['10,1,invite-redeem'],
    'invite.passkey-options' => ['10,1,invite-redeem'],
    'invite.passkey' => ['10,1,invite-redeem'],
    'setup.store' => ['setup'],
    'account.identities.link' => ['10,1,account.identities.link'],
    'account.pgp-key' => ['10,1,account.pgp-key'],
    'mfa.challenge.passkey-options' => ['10,1,mfa-passkey'],
    'mfa.challenge.passkey' => ['10,1,mfa-passkey'],
    'mfa.challenge.totp' => ['mfa-challenge'],
    'mfa.challenge.recovery' => ['mfa-challenge'],
    'confirmation.passkey-options' => ['10,1,confirmation-proof'],
    'confirmation.passkey' => ['10,1,confirmation-proof'],
    'confirmation.totp' => ['confirmation-guess'],
    'confirmation.password' => ['confirmation-guess'],
    'confirmation.upstream' => ['10,1,confirmation-proof'],
    'settings.mail.discover' => ['10,1,mail-connect'],
    'settings.mail.device' => ['10,1,mail-connect'],
    'settings.mail.device.poll' => ['30,1,settings.mail.device.poll'],
    'settings.mail.code' => ['10,1,mail-connect'],
    'settings.mail.secret' => ['10,1,mail-connect'],
    'settings.mail.test' => ['6,1,settings.mail.test'],
    'user-password.update' => ['6,1,user-password.update', 'confirmation-guess'],
    'app-api.users.factors.reset' => ['30,1,users.factors.reset'],
    'users.destroy' => ['10,1,users.destroy'],
    'friend.home' => ['120,1,friend.home'],
    'app-api.tokens.store' => ['20,1,issue-token'],
    'app-api.invitations.store' => ['30,1,invitations.store'],
    'app-api.satellites.store' => ['20,1,issue-token'],
    'app-api.satellites.probe' => ['30,1,satellites.probe'],
    'app-api.connections.test_draft' => ['30,1,connection-test'],
    'app-api.connections.test' => ['30,1,connection-test'],
    'app-api.connections.test_all' => ['6,1,connections.test_all'],
    'app-api.connections.folders' => ['20,1,connections.folders'],
    'app-api.connections.plex.pin' => ['10,1,connections.plex.pin'],
    'app-api.connections.plex.poll' => ['60,1,connections.plex.poll'],
    'app-api.media-shares.plex.show' => ['30,1,media-shares.plex.show'],
    'app-api.media-shares.plex.check' => ['180,1,media-shares.plex.check'],
    'app-api.media-shares.plex.store' => ['30,1,media-shares.plex.store'],
    'app-api.media-shares.plex.prefixes.destroy' => ['30,1,media-shares.plex.prefixes.destroy'],
    'app-api.catalog.plex' => ['30,1,catalog.plex'],
    'app-api.catalog.search' => ['60,1,catalog.search'],
    'connections.store' => ['30,1,connection-test'],
    'connections.update' => ['30,1,connection-test'],
    'selftest' => ['20,1,selftest'],
    'settings.oidc.logo.store' => ['10,1,settings.oidc.logo.store'],
    'api-reference.document' => ['20,1,api-reference.document'],
    'app-api.shares.search' => ['60,1,shares.search'],
    'app-api.shares.rescan' => ['10,1,shares.rescan'],
    'app-api.shares.grants.index' => ['60,1,shares.grants.index'],
    'app-api.shares.grants.bulk' => ['30,1,shares.grants.bulk'],
    'app-api.grants.reactivate' => ['60,1,grants.reactivate'],
    'app-api.grants.destroy' => ['60,1,grants.destroy'],
    'api.me' => ['token-api-token'],
    'api.invitations.store' => ['token-api-token', '30,1,api.invitations.store'],
    'api.invitations.destroy' => ['token-api-token'],
    'api.satellite.heartbeat' => ['token-api-token'],
    'api.satellite.jobs.claim' => ['token-api-token'],
    'api.satellite.jobs.result' => ['token-api-token'],
    'api.satellite.jobs.index_batch' => ['token-api-token'],
    'api.catalog.shares' => ['token-api-token'],
    'api.catalog.level' => ['token-api-token'],
    'api.catalog.share_summary' => ['token-api-token'],
    'broadcasting/auth' => ['120,1,broadcasting/auth'],
];

/**
 * Routes that change state, look like a guess target or take a secret, and carry no limit of their own, with the
 * reason. A new route that matches SENSITIVE and is in neither LIMITS nor here fails.
 */
const UNLIMITED = [
    'password.confirm.store' => 'switched off (404): the confirmation of the whole session is gone, ConfirmationProof replaced it',
    'two-factor.enable' => 'a fresh second factor is asked first (confirmed), no guess target',
    'two-factor.confirm' => 'the code of a secret just made, behind the confirmation of the account',
    'two-factor.disable' => 'a fresh second factor is asked first (confirmed)',
    'passkey.destroy' => 'a fresh second factor is asked first (confirmed)',
    'passkey.rename' => 'a name, no secret',
    'account.email' => 'a fresh second factor first; limited in the service (EmailConfirmation: 10 an hour per account) with one key check at a time (KeyCheck)',
    'account.email.resend' => 'the same service limit and counter as account.email (EmailConfirmation::request)',
    'account.identities.destroy' => 'a fresh second factor is asked first (confirmed)',
    'account.switched-off.allow' => 'a fresh confirmation is asked first (confirmed)',
    'account.switched-off.destroy' => 'a fresh confirmation is asked first (confirmed)',
    'account.recovery-reviewed' => 'closes a notice of the own account, no secret',
    'users.email' => 'an operator act behind its permission and a fresh second factor; the same service limit, counted on the operator',
    'users.email.release' => 'an operator act, behind its permission',
    'setup.skip' => 'a step of the first-run card, no secret',
    'setup.dismiss' => 'the card of the first run, no secret',
    'setup.restore' => 'the card of the first run, no secret',
    'settings.mail.smtp' => 'a fresh second factor is asked first (confirmed)',
    'settings.mail.policy' => 'an operator setting, behind its permission',
    'settings.mail.destroy' => 'a fresh second factor is asked first (confirmed)',
    'app-api.tokens.destroy' => 'revoking an own token, no guess target',
    'app-api.admin.tokens.destroy' => 'an operator act, behind its permission',
];

/** What makes a route sensitive for the check "no limit": its URI. */
const SENSITIVE = '#login|password|confirm|token|invite|passkey|mfa|setup|redeem|mail|two-factor|factor|identit|email#';

it('holds exactly the limits of the table: none dropped, loosened, moved or added', function () {
    $actual = [];
    foreach (RouteCounters::limited(app(Router::class)) as $one) {
        // "N,M,<counter>": the number of requests AND the minutes they are counted for; a limit of 6 for 0 minutes is none.
        $actual[$one['route']][] = $one['named'] ? (string) $one['counter'] : $one['maxAttempts'].','.$one['decayMinutes'].','.$one['counter'];
    }
    ksort($actual);
    $expected = LIMITS;
    ksort($expected);
    // The entries of one route, in the order they run, as the table lists them.
    expect($actual)->toEqual($expected);
});

it('gives no limited route the counter of the person that all of them shared: no throttle without a name', function () {
    $bare = collect(RouteCounters::limited(app(Router::class)))
        ->filter(fn (array $one) => ! $one['named'] && $one['counter'] === null)
        ->map(fn (array $one) => $one['route'].' ('.$one['entry'].')')
        ->all();

    // `throttle:N,M`, `throttle:N` and a throttle with no parameter at all, in a route or in any group.
    expect($bare)->toBe([], 'name a counter as the third parameter: throttle:N,M,<route name or shared group>');
});

it('lets no sensitive route go without a limit unless it is listed with a reason', function () {
    $limited = array_keys(LIMITS);
    $missing = [];
    foreach (app(Router::class)->getRoutes()->getRoutes() as $route) {
        $name = $route->getName() ?? $route->uri();
        $changes = array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) !== [];
        // A page that only shows (the challenge, the confirmation) has nothing to guess; the options of a ceremony do.
        $guess = str_contains($route->uri(), 'options');
        if (! ($changes || $guess) || preg_match(SENSITIVE, $route->uri()) !== 1) {
            continue;
        }
        if (! in_array($name, $limited, true) && ! array_key_exists($name, UNLIMITED)) {
            $missing[] = $name;
        }
    }

    expect($missing)->toBe([], 'a sensitive route without a limit: give it throttle:N,M,<counter>, or list it in UNLIMITED with the reason');
});

it('keeps UNLIMITED honest: a route listed there exists and has no limit', function () {
    $names = collect(app(Router::class)->getRoutes()->getRoutes())->map(fn ($r) => $r->getName() ?? $r->uri())->all();

    foreach (array_keys(UNLIMITED) as $name) {
        expect($names)->toContain($name);
        expect(array_key_exists($name, LIMITS))->toBeFalse("{$name} is limited now: take it out of UNLIMITED");
    }
});

it('keeps a counter of its own per route, apart from the groups that share one on purpose', function () {
    $numeric = collect(RouteCounters::limited(app(Router::class)))->where('named', false);

    foreach ($numeric->groupBy('counter') as $counter => $entries) {
        $routes = $entries->pluck('route')->unique()->all();
        if (array_key_exists((string) $counter, RouteCounters::SHARED)) {
            expect(count($routes))->toBeGreaterThan(1, "the shared counter \"{$counter}\" has one route only: drop it from RouteCounters::SHARED");

            continue;
        }
        // The counter is the name of the route as written in the file (the file's prefix, `app-api.`, is not part of it).
        expect(count($routes))->toBe(1, "the counter \"{$counter}\" is used by several routes: name the group in RouteCounters::SHARED, or give each route its own counter");
        expect($routes[0] === $counter || str_ends_with($routes[0], '.'.$counter))
            ->toBeTrue("the route {$routes[0]} uses the counter \"{$counter}\", not its own name");
    }
});

it('names each shared counter with a reason, and every one is used', function () {
    $used = collect(RouteCounters::limited(app(Router::class)))->where('named', false)->pluck('counter')->unique()->all();

    foreach (RouteCounters::SHARED as $name => $reason) {
        expect($reason)->not->toBe('');
        expect($used)->toContain($name);
    }
});

it('registers every named limiter that a route asks for', function () {
    $missing = collect(RouteCounters::limited(app(Router::class)))
        ->where('named', true)
        ->filter(fn (array $one) => app(RateLimiter::class)->limiter($one['counter']) === null)
        ->pluck('route')
        ->all();

    expect($missing)->toBe([]);
});

it('sees the shapes that share the counter of the person, wherever they are written (self-test of the reading)', function () {
    Route::middleware(['web', 'auth'])->group(function () {
        Route::get('/_probe/grouped', fn () => 'ok')->middleware('throttle:9,1');
    });
    Route::middleware(['web', 'throttle'])->get('/_probe/bare-alias', fn () => 'ok');
    Route::middleware(['web', ThrottleRequests::class])->get('/_probe/bare-class', fn () => 'ok');
    Route::middleware(['web', 'throttle:5'])->get('/_probe/one-number', fn () => 'ok');
    Route::middleware(['web', ThrottleRequests::with(5, 1)])->get('/_probe/with', fn () => 'ok');
    Route::middleware(['web', 'throttle:5,1,counted'])->withoutMiddleware('throttle:5,1,counted')->get('/_probe/without', fn () => 'ok');
    Route::getRoutes()->refreshNameLookups();

    $bare = collect(RouteCounters::limited(app(Router::class)))
        ->filter(fn (array $one) => ! $one['named'] && $one['counter'] === null)
        ->pluck('uri')
        ->sort()
        ->values()
        ->all();

    expect($bare)->toBe([
        '_probe/bare-alias',
        '_probe/bare-class',
        '_probe/grouped',
        '_probe/one-number',
        '_probe/with',
    ]);
});

/**
 * What a named limiter allows, as "requests/seconds" of each of its limits, for a guest and for a signed-in person
 * (the closures of RateLimiter::for are asked as the framework asks them).
 */
const NAMED = [
    'confirmation-guess' => '5/60 20/3600',
    'header-entry' => '30/60',
    'header-invitation' => '10/60',
    'invite-reserve' => '5/3600',
    'login' => '5/60 20/3600 30/60',
    'mfa-challenge' => '5/60 20/3600',
    'oidc-callback' => '30/60',
    'oidc-start' => '20/60',
    'passkeys' => '10/60 30/60',
    'plex-callback' => '30/60',
    'plex-start' => '10/60',
    'setup' => '5/60 20/3600',
    'token-api-token' => '300/60',
    'two-factor' => '5/60 20/3600',
];

it('holds the numbers of every named limiter, for a guest and for a person: none loosened or dropped', function () {
    $actual = [];
    foreach (collect(RouteCounters::limited(app(Router::class)))->where('named', true)->pluck('counter')->unique()->sort() as $name) {
        foreach (['guest', 'person'] as $who) {
            $request = Request::create('/x', 'POST', ['login' => 'sam'], [], [], ['REMOTE_ADDR' => '192.0.2.1']);
            $request->setLaravelSession(app('session.store'));
            if ($who === 'person') {
                $user = new User;
                $user->id = 1;
                $request->setUserResolver(fn () => $user);
            }
            $limits = collect(Arr::wrap(app(RateLimiter::class)->limiter($name)($request)))
                ->map(fn ($limit) => $limit->maxAttempts.'/'.$limit->decaySeconds)
                ->implode(' ');
            $actual[$name][$who] = $limits;
        }
    }

    $expected = array_map(fn (string $limits) => ['guest' => $limits, 'person' => $limits], NAMED);
    ksort($expected);
    expect($actual)->toEqual($expected);
});

it('runs every throttle of every route as our AddressThrottle: no guest key made by the framework', function () {
    $other = collect(RouteCounters::limited(app(Router::class)))
        ->reject(fn (array $one) => $one['class'] === AddressThrottle::class)
        ->map(fn (array $one) => $one['route'].' ('.$one['entry'].')')
        ->all();

    // The alias `throttle` is ours (bootstrap/app.php); a route that names ThrottleRequests itself would key a guest
    // by a SHA-1 of the address again.
    expect($other)->toBe([]);
});

it('reads the minutes of a limit, and a limit with no minutes or no number as 0 (self-test of the reading)', function () {
    Route::middleware(['web', 'throttle:6,0,probe-zero'])->get('/_probe/zero', fn () => 'ok');
    Route::middleware(['web', 'throttle:6,x,probe-word'])->get('/_probe/word', fn () => 'ok');
    Route::middleware(['web', 'throttle:6,3,probe-three'])->get('/_probe/three', fn () => 'ok');
    Route::middleware(['web', 'throttle:6'])->get('/_probe/default', fn () => 'ok');
    Route::getRoutes()->refreshNameLookups();

    $minutes = collect(RouteCounters::limited(app(Router::class)))
        ->filter(fn (array $one) => str_starts_with($one['uri'], '_probe/'))
        ->mapWithKeys(fn (array $one) => [$one['uri'] => $one['decayMinutes']])
        ->all();

    expect($minutes)->toBe(['_probe/zero' => 0, '_probe/word' => 0, '_probe/three' => 3, '_probe/default' => 1]);
});

it('holds the budget of each shared group: the numbers are those the routes had before', function () {
    $maxima = collect(RouteCounters::limited(app(Router::class)))
        ->where('named', false)
        ->whereIn('counter', array_keys(RouteCounters::SHARED))
        ->groupBy('counter')
        ->map(fn ($entries) => $entries->pluck('maxAttempts')->unique()->values()->all())
        ->all();

    expect($maxima)->toEqualCanonicalizing([
        'issue-token' => [20],
        'invite-redeem' => [10],
        'confirmation-proof' => [10],
        'mfa-passkey' => [10],
        'mail-connect' => [10],
        'connection-test' => [30],
    ]);
});

it('leaves the other limits alone when one is used up', function () {
    Route::middleware(['web', 'auth'])->get('/_probe/a', fn () => 'ok')->middleware('throttle:2,1,probe-a');
    Route::middleware(['web', 'auth'])->get('/_probe/b', fn () => 'ok')->middleware('throttle:2,1,probe-b');
    $this->actingAs(User::factory()->create());

    $this->get('/_probe/a')->assertOk();
    $this->get('/_probe/a')->assertOk();
    $this->get('/_probe/a')->assertStatus(429);

    $this->get('/_probe/b')->assertOk();
    $this->get('/_probe/b')->assertOk();
});

it('shows the counter-test: without a counter name the same two routes use up each other', function () {
    Route::middleware(['web', 'auth'])->get('/_probe/c', fn () => 'ok')->middleware('throttle:2,1');
    Route::middleware(['web', 'auth'])->get('/_probe/d', fn () => 'ok')->middleware('throttle:2,1');
    $this->actingAs(User::factory()->create());

    $this->get('/_probe/c')->assertOk();
    $this->get('/_probe/c')->assertOk();

    // The failing behaviour of before: d answers 429 though nothing was asked of it.
    $this->get('/_probe/d')->assertStatus(429);
});

it('keeps a shared counter shared: the routes of a group use up one budget', function () {
    Route::middleware(['web', 'auth'])->get('/_probe/e', fn () => 'ok')->middleware('throttle:2,1,probe-group');
    Route::middleware(['web', 'auth'])->get('/_probe/f', fn () => 'ok')->middleware('throttle:2,1,probe-group');
    $this->actingAs(User::factory()->create());

    $this->get('/_probe/e')->assertOk();
    $this->get('/_probe/f')->assertOk();
    $this->get('/_probe/e')->assertStatus(429);
    $this->get('/_probe/f')->assertStatus(429);
});

it('keeps no address and no name in a key in plain text', function () {
    Route::middleware(['web', 'auth'])->get('/_probe/g', fn () => 'ok')->middleware('throttle:5,1,probe-g');
    Route::middleware('web')->get('/_probe/h', fn () => 'ok')->middleware('throttle:5,1,probe-h');
    $person = User::factory()->create(['username' => 'plain-name-of-a-person']);

    $this->actingAs($person)->get('/_probe/g')->assertOk();
    auth()->logout();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])->get('/_probe/h')->assertOk();

    $store = Cache::store()->getStore();
    $keys = array_keys((fn () => $this->storage)->call($store));

    expect($keys)->not->toBeEmpty();
    foreach ($keys as $key) {
        expect($key)->not->toContain('plain-name-of-a-person')->not->toContain('203.0.113.77');
    }
});
