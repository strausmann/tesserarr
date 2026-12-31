<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Audit\Actor;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Issues one invitation: `recovery <operator id> <account id>`, `access
 * <issuer id>`, or `token
 * <owner id> <token id>` for an access invitation through an API access. The
 * barrier point `invitation.issue` sits before the commit.
 */
final class IssueInvitation implements RaceScenario
{
    public function __construct(private readonly InvitationService $invitations) {}

    public function run(array $arguments): mixed
    {
        [$mode, $user] = $arguments;
        $other = $arguments[2] ?? 0;
        $actor = User::query()->findOrFail((int) $user);

        if ($mode === 'access') {
            return ['invitation' => (int) $this->invitations->issue(Actor::user($actor))->invitation->getKey()];
        }

        $issued = $mode === 'token'
            ? $this->invitations->issue(Actor::token(PersonalAccessToken::query()->findOrFail((int) $other), $actor))
            : $this->invitations->issue(Actor::user($actor), InvitationKind::Recovery, User::query()->findOrFail((int) $other));

        return ['invitation' => (int) $issued->invitation->getKey()];
    }
}
