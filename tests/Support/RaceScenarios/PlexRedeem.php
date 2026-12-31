<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Identity\Plex\PlexPinFlow;
use App\Identity\Plex\PlexSignIn;
use App\Identity\Plex\PlexSignInFailed;

/**
 * The first Plex sign-in of a person: redeems the invitation with the plain token in the first argument for the Plex
 * account whose number is the second argument. The test chooses where it stops: `invitation.consume` (no account
 * locked yet) or `method.entered` (the lock of the guard held, Plex checked). Reports "ok" with the account, or why not.
 */
final class PlexRedeem implements RaceScenario
{
    public function __construct(private readonly PlexSignIn $signIn) {}

    public function run(array $arguments): mixed
    {
        try {
            $user = $this->signIn->complete(new IdentityClaim(LoginMethod::Plex, 'plex', $arguments[1]), PlexPinFlow::REDEEM, $arguments[0], '192.0.2.1');
        } catch (PlexSignInFailed $failed) {
            return ['outcome' => 'refused: '.$failed->reason];
        }

        return ['outcome' => 'ok', 'user' => $user->id];
    }
}
