<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Helpers for the header sign-in tests (task 15). Loaded by tests/Pest.php.
| The proxy is simulated by the request: the direct peer (REMOTE_ADDR) and
| the headers it adds. Subjects, names and addresses are synthetic.
*/

use App\Audit\Actor;
use App\Authorization\Roles;
use App\Identity\AttachReason;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

const HEADER_TEST_SECRET = 'header-auth-test-secret-0123456789ab';

/** Switches the header sign-in on and sets it up the way a container would (proxy 192.0.2.0/24, a 36 byte secret, Pangolin). */
function enableHeaderAuth(array $overrides = []): void
{
    config(['tesserarr.header_auth' => array_replace_recursive([
        'secret' => HEADER_TEST_SECRET,
        'secret_header' => null,
        'proxies' => ['192.0.2.0/24'],
        'preset' => 'pangolin',
        'headers' => ['subject' => null, 'name' => null, 'email' => null],
    ], $overrides)]);
    app(Settings::class)->set('login.header.enabled', true, Actor::cli('test'));
}

/**
 * An account with the header identity $subject, issued by the header $source
 * (the identity is namespaced by it: `header:<source>`; Pangolin's id header by default).
 */
function headerAccount(string $subject, ?User $user = null, string $source = 'remote-user-id'): User
{
    $user ??= User::factory()->withRole(Roles::USER)->create();
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Header, 'header:'.$source, $subject), AttachReason::Invited);

    return $user;
}

/**
 * The entry as the proxy sends it. $headers override the defaults (the secret
 * and a Pangolin subject, name and address); a null value drops the header.
 * $server sets the peer ('REMOTE_ADDR') and other server variables.
 *
 * @param  array<string, string|null>  $headers
 * @param  array<string, string>  $server
 */
function headerEntry(array $headers = [], array $server = []): TestResponse
{
    $headers = array_filter([
        'X-Tesserarr-Header-Auth' => HEADER_TEST_SECRET,
        'Remote-User-Id' => 'portal-user-1',
        'Remote-Name' => 'Alice Example',
        'Remote-Email' => 'alice@portal.example.org',
        ...$headers,
    ], fn (?string $value) => $value !== null);

    return test()->withServerVariables(['REMOTE_ADDR' => '192.0.2.2', ...$server])->withHeaders($headers)->get(route('header.enter'));
}

/** Believes X-Forwarded-For of every peer for the rest of the test (TESSERARR_TRUSTED_PROXIES=*). */
function trustAllForwardedFor(): void
{
    TrustProxies::at('*');
}

/**
 * The reasons of the "Header sign-in refused" log lines written while $run runs.
 *
 * @return list<string>
 */
function headerRefusals(Closure $run): array
{
    $reasons = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$reasons): void {
        if ($e->message === 'Header sign-in refused') {
            $reasons[] = (string) ($e->context['reason'] ?? '');
        }
    });
    $run();

    return $reasons;
}
