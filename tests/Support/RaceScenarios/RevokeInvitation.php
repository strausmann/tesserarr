<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Audit\Actor;
use App\Invitations\InvitationService;
use App\Models\User;

/** Revokes the invitation with the id of the first argument, as the account named in the second. */
final class RevokeInvitation implements RaceScenario
{
    public function __construct(private readonly InvitationService $invitations) {}

    public function run(array $arguments): mixed
    {
        $actor = User::query()->where('username', $arguments[1])->firstOrFail();
        $this->invitations->revoke((int) $arguments[0], Actor::user($actor));

        return ['outcome' => 'revoked'];
    }
}
