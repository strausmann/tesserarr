<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Identity\Oidc\OidcFlow;
use App\Identity\Oidc\OidcProvider;
use App\Identity\Oidc\OidcSignIn;
use App\Identity\Oidc\OidcSignInFailed;

/**
 * The first OIDC sign-in of a subject (task 13): the verified claims of the
 * provider in the first argument (its id) for the subject in the second, with
 * the address in the third, email_verified true. Auto-link binds the
 * identity; the call stops at the barrier point `identity.create`. Reports
 * "ok" with the account and whether this side bound it, or the refusal.
 */
final class CreateIdentity implements RaceScenario
{
    public function __construct(private readonly OidcSignIn $signIn) {}

    public function run(array $arguments): mixed
    {
        $provider = OidcProvider::query()->findOrFail((int) $arguments[0]);
        $flow = new OidcFlow((int) $provider->getKey(), 'state', 'nonce', 'verifier', OidcFlow::SIGN_IN, null, time());

        try {
            $result = $this->signIn->complete($provider, [
                'sub' => $arguments[1],
                'email' => $arguments[2],
                'email_verified' => true,
                'auth_time' => time(),
            ], $flow, '192.0.2.1');
        } catch (OidcSignInFailed $failed) {
            return ['outcome' => 'refused: '.$failed->reason];
        }

        return ['outcome' => 'ok', 'user' => $result->user->id, 'linked' => $result->autoLinked];
    }
}
