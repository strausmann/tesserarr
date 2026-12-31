<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Identity\SignInGate;
use App\Identity\SignInWay;
use App\Mfa\SignInEpoch;
use App\Models\User;

/**
 * Signs in the account of the first argument with its password through the gate, which the barrier point
 * `sign-in.locked` holds while it has the row of the account. Reports whether that session is over afterwards.
 */
final class EnterTheGate implements RaceScenario
{
    public function __construct(private readonly SignInGate $gate) {}

    public function run(array $arguments): mixed
    {
        $user = User::query()->findOrFail((int) $arguments[0]);
        $session = app('session.store');
        request()->setLaravelSession($session);
        $this->gate->enter($user, SignInWay::password($user));
        // The change that waited for the row commits now.
        $deadline = microtime(true) + 10;
        while (! SignInEpoch::outdated($session, $user) && microtime(true) < $deadline) {
            usleep(20_000);
        }

        return ['outdated' => SignInEpoch::outdated($session, $user)];
    }
}
