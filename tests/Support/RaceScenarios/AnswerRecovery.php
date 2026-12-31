<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Identity\DisabledSignIns;
use App\Identity\SignInGate;
use App\Identity\SignInRefused;
use App\Identity\SignInWay;
use App\Mfa\SessionAuthContext;
use App\Mfa\SignInEpoch;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;

/**
 * One side of a race over a waiting recovery (ADR-0037), for the account of the first argument:
 *
 * - `reject`: a session of another way says "that was not me" (held at `recovery.rejecting`);
 * - `prove`: a session of the noted way, the password, has proven the factor (held at `recovery.switching`);
 * - `sign-in`: a sign-in with the password, checked before the other side committed, enters the gate.
 *
 * The second argument names which.
 */
final class AnswerRecovery implements RaceScenario
{
    public function __construct(private readonly DisabledSignIns $disabled, private readonly SignInGate $gate) {}

    public function run(array $arguments): mixed
    {
        $user = User::query()->findOrFail((int) $arguments[0]);
        $session = app('session.store');
        request()->setLaravelSession($session);

        if ($arguments[1] === 'sign-in') {
            try {
                $this->gate->enter($user, SignInWay::password($user));
            } catch (SignInRefused $refused) {
                return ['refused' => $refused->reason];
            }

            return ['refused' => null];
        }

        Auth::login($user);
        SignInEpoch::remember($session, $user);

        try {
            $done = $arguments[1] === 'reject'
                ? $this->disabled->reject($user, $session)
                : $this->disabled->proved($user, SessionAuthContext::password($user)->withSecondFactor(), $session);
        } catch (AuthenticationException) {
            return ['ended' => true, 'done' => false];
        }

        return ['ended' => false, 'done' => $done];
    }
}
