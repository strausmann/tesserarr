<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Audit\Actor;
use App\Catalog\BulkGrantAction;
use App\Catalog\GrantChange;
use App\MediaShares\MediaShare;
use App\Models\User;

/** Grants one folder to an account: `<actor id> <account id> <share id> <path>`; barrier point `grants.locked`. */
final class GrantAccount implements RaceScenario
{
    public function __construct(private readonly BulkGrantAction $action) {}

    public function run(array $arguments): mixed
    {
        [$by, $account, $share, $path] = $arguments;
        $actor = User::query()->findOrFail((int) $by);
        $change = GrantChange::grantUser((int) $account);

        return ['changed' => $this->action->apply(Actor::user($actor), $actor, MediaShare::query()->findOrFail((int) $share), [$path], $change)->changed];
    }
}
