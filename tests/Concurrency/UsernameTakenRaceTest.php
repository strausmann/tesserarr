<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Invitations\Invitation;
use App\Invitations\InvitationService;
use App\Invitations\UsernameTaken;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdvisoryBarrier;

/*
| The window of #208 with two processes: a person redeems with the username they chose while a second process takes
| the same name, committed before the barrier opens. The redemption's INSERT is refused by the unique index, and the
| redemption must answer it as UsernameTaken (422 on `username`), never as an unexplained error, with the invitation
| still redeemable.
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('identities')->delete();
    DB::table('invitations')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    (new RolesSeeder)->run();
});

it('answers UsernameTaken when another process takes the chosen name during the redemption', function () {
    $service = app(InvitationService::class);
    $reservation = $service->reserve($service->issue(Actor::cli('test'))->plainToken, '192.0.2.1');

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'invitation.consume', 'scenario' => 'Complete', 'args' => [(string) $reservation->invitationId, $reservation->kind->value, $reservation->tokenHash, $reservation->secret, (string) $reservation->accountId, 'kim', 'chosen']],
        ['point' => 'invitation.consume', 'scenario' => 'TakeUsername', 'args' => ['kim']],
    ]);

    $redemption = $results[0]['result']['outcome'] ?? 'error: '.$results[0]['error'];
    $invitation = Invitation::query()->findOrFail($reservation->invitationId);

    // The other process committed the name before the barrier opened: the redemption is told, not crashed, and the
    // invitation stays redeemable. No timing can change this result.
    expect($redemption)->toBe(UsernameTaken::class, json_encode($results))
        ->and($results[1]['result']['outcome'] ?? null)->toBe('ok')
        ->and(User::query()->where('username', 'kim')->count())->toBe(1)
        ->and(User::query()->where('username', 'kim')->value('display_name'))->toBe('Early')
        ->and($invitation->redeemed_at)->toBeNull()
        ->and(DB::table('invitations')->where('id', $invitation->getKey())->value('reservation_hash'))->toBe($reservation->hash())
        ->and(DB::table('identities')->count())->toBe(0);
});
