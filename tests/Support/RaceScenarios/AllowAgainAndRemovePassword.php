<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Http\Controllers\Account\SwitchedOffSignInController;
use App\Identity\LoginMethodGuard;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * The account of the first argument allows its switched-off identity (the second argument) again, through
 * SwitchedOffSignInController::allow, and then removes its password under LoginMethodGuard::assertKeepsOne, the rule of
 * every removal by the holder. Two requests, each committed.
 */
final class AllowAgainAndRemovePassword implements RaceScenario
{
    public function __construct(private readonly SwitchedOffSignInController $controller, private readonly LoginMethodGuard $guard) {}

    public function run(array $arguments): mixed
    {
        $user = User::query()->findOrFail((int) $arguments[0]);
        Auth::setUser($user);
        $this->controller->allow($user, 'identity', (int) $arguments[1]);
        $this->guard->assertKeepsOne($user, function () use ($user): void {
            $user->forceFill(['password' => null])->save();
        });

        return ['swapped' => true];
    }
}
