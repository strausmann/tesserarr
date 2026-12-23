<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Concurrency\ConcurrencyBarrier;
use App\Models\User;
use App\Tokens\TokenIssuer;
use Illuminate\Support\Facades\DB;

/**
 * The account named in the first argument issues a token for itself (TokenIssuer::issue) and keeps the first lock on its
 * row for a while, so that a second request of the same account arrives while it is held. Both start together at the
 * barrier point `operators.check`. With a share lock that is later raised to an update lock, both would hold the share
 * and wait for each other. Reports that the token was issued.
 */
final class IssueTokenHoldingRow implements RaceScenario
{
    public function __construct(private readonly TokenIssuer $issuer, private readonly ConcurrencyBarrier $barrier) {}

    public function run(array $arguments): mixed
    {
        $user = User::query()->where('username', $arguments[0])->firstOrFail();
        $this->barrier->reached('operators.check');

        $held = false;
        DB::listen(function ($query) use (&$held): void {
            if (! $held && str_contains($query->sql, 'from "users"') && preg_match('/for (share|update)/i', $query->sql) === 1) {
                $held = true;
                usleep(1_500_000);
            }
        });

        $this->issuer->issue($user, Actor::user($user), 'race', [Permission::TokensManageOwn]);

        return ['issued' => true];
    }
}
