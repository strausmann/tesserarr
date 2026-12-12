<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Helpers for the Plex sign-in tests (task 14). Loaded by tests/Pest.php.
| plex.tv is FakePlex: synthetic ids, codes and tokens.
*/

use App\Audit\Actor;
use App\Authorization\Roles;
use App\Identity\AttachReason;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\Oidc\OidcHttpClient;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Testing\TestResponse;
use Tests\Support\Plex\FakePlex;

/** The fake plex.tv bound as the HTTP client of this test. */
function fakePlex(): FakePlex
{
    if (! app()->bound(FakePlex::class)) {
        app()->instance(FakePlex::class, new FakePlex);
        app()->bind(OidcHttpClient::class, fn () => app(FakePlex::class));
    }

    return app(FakePlex::class);
}

/** Switches the Plex sign-in on (the operator's setting). */
function enablePlex(): void
{
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
}

/** An account with the Plex identity of the Plex account number $plexId. */
function plexAccount(int|string $plexId, ?User $user = null): User
{
    $user ??= User::factory()->withRole(Roles::USER)->create();
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Plex, 'plex', (string) $plexId), AttachReason::Invited);

    return $user;
}

/**
 * A whole sign-in at the fake plex.tv: start, the person approves, the callback.
 *
 * @param  array<string, string>  $body
 */
function plexSignIn(array $body = [], bool $approve = true): TestResponse
{
    test()->post(route('plex.start'), $body)->assertRedirect();
    if ($approve) {
        fakePlex()->approve();
    }

    return test()->get(route('plex.callback'));
}
