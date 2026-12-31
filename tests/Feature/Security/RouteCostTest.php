<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Throttle\RouteCounters;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route as RouteFacade;

use function Tests\Support\isPublicRoute;

/*
| What an account can make the instance do by asking often. A signed-in route starts no process, asks no other
| machine, sends no mail, reads or writes no file and runs no large query without a limit: either a throttle of the
| route (held by RouteCountersTest) or a limit in the code it calls. Every signed-in route without a throttle stands
| below with what it does instead, so a new one fails until somebody has looked at what it costs.
|
| Not covered: what a route costs cannot be read from the registration, the table is a judgement.
*/

const SHOWS = 'a page or an answer from rows of this database, paged or bounded by what operators created';
const WRITES = 'changes a few rows or the own session';
const SESSION_ONLY = 'reads or writes the own session only';

/** Route name (the URI where there is none) => why it needs no limit of its own. */
const WITHOUT_THROTTLE = [
    // Limited in the service it calls.
    'account.email' => 'EmailConfirmation counts 10 requests an hour per account before it checks a key or queues a mail',
    'account.email.resend' => 'the same request and counter of EmailConfirmation',
    'users.email' => 'the same request of EmailConfirmation, counted on the operator',
    // Costs something, and why no limit.
    'settings.mail.callback' => 'asks the mail provider only for the one answer of a code sign-in that was started (mail-connect limit) and ends it',
    'status' => 'lists the backup folder; the page reloads itself on every live event of a test run, which a limit would break',

    'account' => SHOWS,
    'account.activity' => SHOWS,
    'account.recovery-codes' => SHOWS,
    'account.recovery-codes.fresh' => SHOWS,
    'account.recovery-codes.regenerate' => WRITES,
    'account.identities.destroy' => WRITES,
    'account.switched-off.allow' => WRITES,
    'account.switched-off.destroy' => WRITES,
    'account.recovery-reviewed' => WRITES,
    'account.recovery.accept' => WRITES,
    'account.recovery.reject' => WRITES,
    'account.pgp-key.destroy' => WRITES,
    'account.pgp-key.hold.destroy' => WRITES,
    'appearance.edit' => SHOWS,
    'language.update' => WRITES,
    'profile.edit' => SHOWS,
    'profile.update' => WRITES,
    'security.edit' => SHOWS,
    'settings' => 'a redirect',
    'api-reference' => 'one static page; the document it loads has its own limit',

    'confirmation.show' => SESSION_ONLY,
    'mfa.challenge' => SHOWS,
    'mfa.enroll' => SHOWS,
    'password.confirm.store' => 'answers 404',
    'logout' => 'ends the own session',
    'passkey.destroy' => WRITES,
    'passkey.rename' => WRITES,
    'two-factor.confirm' => WRITES,
    'two-factor.enable' => WRITES,
    'two-factor.disable' => WRITES,
    'two-factor.qr-code' => SESSION_ONLY,
    'two-factor.secret-key' => SESSION_ONLY,

    'audit.index' => SHOWS,
    'catalog.index' => SHOWS,
    'dashboard' => SHOWS,
    'home' => 'a redirect to the start page of the account',
    'friend.home' => SHOWS,
    'tokens.index' => SHOWS,
    'setup.wizard' => SHOWS,
    'setup.dismiss' => WRITES,
    'setup.restore' => WRITES,
    'setup.skip' => WRITES,

    'connections.index' => SHOWS,
    'connections.create' => SHOWS,
    'connections.show' => SHOWS,
    'connections.destroy' => WRITES,
    'satellites.index' => SHOWS,
    'media-shares.index' => SHOWS,
    'media-shares.create' => SHOWS,
    'media-shares.store' => WRITES,
    'media-shares.update' => WRITES,
    'media-shares.destroy' => WRITES,
    'media-shares.grants' => SHOWS,

    'roles.index' => SHOWS,
    'roles.store' => WRITES,
    'roles.update' => WRITES,
    'roles.destroy' => WRITES,
    'users.index' => SHOWS,
    'users.show' => SHOWS,
    'users.email.release' => WRITES,
    'users.lock' => WRITES,
    'users.unlock' => WRITES,
    'users.role' => WRITES,

    'settings.general.edit' => SHOWS,
    'settings.general.update' => WRITES,
    'settings.mail.edit' => SHOWS,
    'settings.mail.smtp' => 'stores the settings; nothing is connected until a mail is sent',
    'settings.mail.policy' => WRITES,
    'settings.mail.destroy' => WRITES,
    'settings.sign-in.edit' => SHOWS,
    'settings.sign-in.update' => WRITES,
    'settings.header.update' => WRITES,
    'settings.plex.update' => WRITES,
    'settings.oidc.store' => 'stores the provider; its discovery is asked at a sign-in, which is limited',
    'settings.oidc.update' => 'stores the provider; its discovery is asked at a sign-in, which is limited',
    'settings.oidc.destroy' => WRITES,
    'settings.oidc.logo.destroy' => WRITES,

    'app-api.me' => SHOWS,
    'app-api.me.ui.collapsed' => WRITES,
    'app-api.users.show' => SHOWS,
    'app-api.tokens.destroy' => WRITES,
    'app-api.admin.tokens.destroy' => WRITES,
    'app-api.invitations.destroy' => WRITES,
    'app-api.satellites.destroy' => WRITES,
    'app-api.catalog.level' => SHOWS,
];

/** @return list<string> the signed-in routes that carry no throttle middleware */
function signedInWithoutThrottle(): array
{
    $limited = array_column(RouteCounters::limited(app(Router::class)), 'route');

    return collect(RouteFacade::getRoutes()->getRoutes())
        ->filter(fn (Route $route) => array_intersect(['web', 'session-api', 'token-api'], $route->gatherMiddleware()) !== [] && ! isPublicRoute($route))
        ->map(fn (Route $route) => $route->getName() ?? $route->uri())
        ->reject(fn (string $name) => in_array($name, $limited, true))
        ->values()
        ->all();
}

it('lists every signed-in route without a throttle with what it costs', function () {
    $unlisted = array_values(array_diff(signedInWithoutThrottle(), array_keys(WITHOUT_THROTTLE)));

    expect($unlisted)->toBe([], 'a signed-in route without a limit: throttle it (throttle:N,M,<counter>) if it starts a process, asks another machine, sends mail, touches files or runs a large query, else list it in WITHOUT_THROTTLE with the reason');
});

it('keeps the list honest: every entry is a signed-in route that still has no throttle', function () {
    expect(array_values(array_diff(array_keys(WITHOUT_THROTTLE), signedInWithoutThrottle())))->toBe([]);
});
