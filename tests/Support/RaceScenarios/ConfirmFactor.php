<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Models\User;
use Laravel\Fortify\Fortify;

/** The account of the first argument confirms an authenticator app: it has a second factor from then on. */
final class ConfirmFactor implements RaceScenario
{
    public function run(array $arguments): mixed
    {
        User::query()->findOrFail((int) $arguments[0])->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
        ])->save();

        return ['confirmed' => true];
    }
}
