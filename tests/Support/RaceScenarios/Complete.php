<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Invitations\FirstFactor;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Invitations\Reservation;
use App\Invitations\UsernameTaken;
use Carbon\CarbonImmutable;

/**
 * Completes a reservation with a password (task 11, K19). Arguments:
 * invitation id, kind, token hash, reservation secret, account id, username,
 * and optionally `chosen` when the username is one the person chose (#208).
 */
final class Complete implements RaceScenario
{
    public function __construct(private readonly InvitationService $invitations) {}

    public function run(array $arguments): mixed
    {
        [$id, $kind, $tokenHash, $secret, $account, $username] = $arguments;
        $chosen = ($arguments[6] ?? '') === 'chosen';
        $reservation = new Reservation((int) $id, InvitationKind::from($kind), $tokenHash, $secret, (int) $account, CarbonImmutable::now()->addMinutes(5), $username);
        $claim = new IdentityClaim(LoginMethod::Password, 'local', (string) $account, username: $username, usernameChosen: $chosen);

        try {
            $redeemed = $this->invitations->complete($reservation, $claim, FirstFactor::password('a-long-password-1'), '192.0.2.1');
        } catch (InvitationNotRedeemable $refused) {
            return ['outcome' => InvitationNotRedeemable::class, 'reason' => $refused->reason];
        } catch (UsernameTaken) {
            return ['outcome' => UsernameTaken::class];
        }

        return ['outcome' => 'ok', 'user' => $redeemed->user->id];
    }
}
