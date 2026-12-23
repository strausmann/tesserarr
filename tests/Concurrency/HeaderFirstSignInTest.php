<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Identity\Identity;
use App\Invitations\Invitation;
use App\Invitations\InvitationService;
use App\Models\User;
use App\Settings\Settings;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdvisoryBarrier;

/*
| Two first header sign-ins of the same subject at the same moment (Go audit
| #5.3, task 15), each with an invitation of its own: both pass the barrier
| `invitation.consume`; one makes the account and binds the identity, the
| other loses on the unique index of the identity and signs in as that
| account, its own invitation left unused. No error, one account, one
| identity, one invitation used.
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('app_settings')->delete();
    DB::table('identities')->delete();
    DB::table('invitations')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    (new RolesSeeder)->run();
});

it('signs in the loser of a concurrent first header sign-in as the existing user', function () {
    // The redemption refuses while the method is off (ADR-0022), so it is on for the race.
    app(Settings::class)->set('login.header.enabled', true, Actor::cli('test'));
    $invitations = app(InvitationService::class);
    $first = $invitations->issue(Actor::cli('test'))->plainToken;
    $second = $invitations->issue(Actor::cli('test'))->plainToken;

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'invitation.consume', 'scenario' => 'HeaderSignIn', 'args' => [$first, 'same-subject']],
        ['point' => 'invitation.consume', 'scenario' => 'HeaderSignIn', 'args' => [$second, 'same-subject']],
    ]);

    expect(array_map(fn (array $r) => $r['result']['outcome'] ?? 'error: '.$r['error'], $results))->each->toBe('ok')
        ->and(array_values(array_unique(array_column(array_column($results, 'result'), 'user'))))->toHaveCount(1)
        ->and(Identity::query()->count())->toBe(1)
        ->and(User::query()->count())->toBe(1)
        ->and(Invitation::query()->whereNotNull('redeemed_by_user_id')->count())->toBe(1);
});
