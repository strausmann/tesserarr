<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Concurrency\ConcurrencyBarrier;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LinkIntent;
use App\Identity\LinkRefused;
use App\Identity\LoginMethod;
use App\Models\User;

/**
 * The account named in the first argument links Plex (account number in the second) at the same time as the operator of
 * DisablePlexHoldingRow, who is the same person. It meets that process at the barrier point `operators.check`, waits
 * until the operator holds his row, and then links. Reports whether it linked, or why it was refused.
 */
final class LinkPlexOwn implements RaceScenario
{
    public function __construct(private readonly IdentityLinker $linker, private readonly ConcurrencyBarrier $barrier) {}

    public function run(array $arguments): mixed
    {
        $user = User::query()->where('username', $arguments[0])->firstOrFail();
        $intent = LinkIntent::query()->where('user_id', $user->getKey())->whereNull('used_at')->firstOrFail();
        $this->barrier->reached('operators.check');
        usleep(400_000);

        try {
            $this->linker->link($user, $intent, new IdentityClaim(LoginMethod::Plex, 'plex', $arguments[1]));
        } catch (LinkRefused $refused) {
            return ['linked' => false, 'reason' => $refused->reason];
        }

        return ['linked' => true];
    }
}
