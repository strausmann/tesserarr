<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Identity\Header\HeaderSignIn as HeaderSignInService;
use App\Identity\Header\HeaderSignInFailed;
use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;

/**
 * The first header sign-in of a subject (task 15): redeems the invitation with
 * the plain token in the first argument for the header identity whose subject
 * is the second argument; the call stops at the barrier point
 * `invitation.consume` before the conditional UPDATE. Reports "ok" with the
 * account, or the reason of the refusal.
 */
final class HeaderSignIn implements RaceScenario
{
    public function __construct(private readonly HeaderSignInService $signIn) {}

    public function run(array $arguments): mixed
    {
        $claim = new IdentityClaim(LoginMethod::Header, 'header:remote-user-id', $arguments[1], null, null, 'Race Person');

        try {
            $user = $this->signIn->complete($claim, $arguments[0], '192.0.2.1');
        } catch (HeaderSignInFailed $failed) {
            return ['outcome' => 'refused: '.$failed->reason];
        }

        return ['outcome' => 'ok', 'user' => $user->id];
    }
}
