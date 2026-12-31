<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\SignInEpoch;
use App\Models\User;
use Illuminate\Support\Facades\Config;

// A session kept through its own change, after a request beside it saved the old number over the new one.

function keptSessionWithStaleNumber(User $user): void
{
    SignInEpoch::raise($user);
    SignInEpoch::keep(session()->driver(), $user);
    session()->put(SignInEpoch::SESSION_KEY, 0);
}

it('goes on after an idle time as long as the session lives', function () {
    Config::set('session.lifetime', 120);
    $user = User::factory()->create();
    keptSessionWithStaleNumber($user);

    $this->travel(119)->minutes();

    expect(SignInEpoch::outdated(session()->driver(), $user))->toBeFalse()
        ->and(session(SignInEpoch::SESSION_KEY))->toBe($user->sign_in_epoch);
});

it('ends with any later change all the same', function () {
    $user = User::factory()->create();
    keptSessionWithStaleNumber($user);

    SignInEpoch::raise($user);

    expect(SignInEpoch::outdated(session()->driver(), $user))->toBeTrue();
});
