<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;

/** Reserves an invitation (task 11, K19). Arguments: plain token. */
final class Reserve implements RaceScenario
{
    public function __construct(private readonly InvitationService $invitations) {}

    public function run(array $arguments): mixed
    {
        try {
            $reservation = $this->invitations->reserve($arguments[0], '192.0.2.1');
        } catch (InvitationNotRedeemable $refused) {
            return ['outcome' => InvitationNotRedeemable::class, 'reason' => $refused->reason];
        }

        return ['outcome' => 'ok', 'account' => $reservation->accountId];
    }
}
