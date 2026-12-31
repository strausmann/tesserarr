<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Mail\InvalidRecipientKey;
use App\Mail\KeyCheck;
use App\Mail\RecipientKey;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * The account of the first argument, signed in, hands in the key in the file of the third, and the check of it runs
 * the script of the second (which takes as long as the test lets it). Reports `ok` or why the key was refused.
 */
final class CheckKeySlowly implements RaceScenario
{
    public function run(array $arguments): mixed
    {
        Auth::setUser(User::query()->where('username', $arguments[0])->firstOrFail());
        app()->instance(KeyCheck::class, new KeyCheck(60.0, $arguments[1]));

        try {
            RecipientKey::fromArmored((string) file_get_contents($arguments[2]));
        } catch (InvalidRecipientKey $invalid) {
            return $invalid->reason;
        }

        return 'ok';
    }
}
