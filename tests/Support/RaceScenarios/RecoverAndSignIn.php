<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Concurrency\ConcurrencyBarrier;
use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Identity\SignInGate;
use App\Identity\SignInRefused;
use App\Identity\SignInWay;
use App\Invitations\InvitationService;
use App\Mfa\SignInEpoch;

/**
 * Redeems the recovery link in the first argument, stops at the barrier point
 * `session.epoch` (the redemption is committed) and signs in, as the
 * controllers do. Reports whether that session is already over.
 */
final class RecoverAndSignIn implements RaceScenario
{
    public function __construct(
        private readonly InvitationService $invitations,
        private readonly ConcurrencyBarrier $barrier,
    ) {}

    public function run(array $arguments): mixed
    {
        $claim = new IdentityClaim(LoginMethod::Oidc, 'example', 'race-recover', 'race-recover');
        $redeemed = $this->invitations->redeem($arguments[0], $claim, '192.0.2.1');

        $this->barrier->reached('session.epoch');

        $session = app('session.store');
        request()->setLaravelSession($session);
        $user = $redeemed->user;
        try {
            app(SignInGate::class)->enter($user, SignInWay::identity($user, (int) $user->identities()->where('method', 'oidc')->value('id')));
        } catch (SignInRefused) {
            return ['outdated' => true];
        }

        return ['outdated' => SignInEpoch::outdated($session, $user)];
    }
}
