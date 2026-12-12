<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Invitations\Reservation;
use App\Invitations\SetupCode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdvisoryBarrier;

/*
| Two-step redemption under races (task 11, K19, H18): the reservation and
| its completion are single conditional UPDATEs of InvitationStore, so of two
| requests at the same moment exactly one gets through. The setup code makes
| exactly one first operator.
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('passkeys')->delete();
    DB::table('identities')->delete();
    DB::table('invitations')->delete();
    // The setup race completes the first run for good (SetupCode::COMPLETED).
    DB::table('app_settings')->where('key', SetupCode::COMPLETED)->delete();
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    (new RolesSeeder)->run();
});

/** @param  list<array{exit: int|null, ok: bool, result: mixed, error: string|null, output: string}>  $results */
function raceOutcomes(array $results): array
{
    return array_map(fn (array $r) => is_array($r['result']) ? $r['result']['outcome'] : 'error: '.$r['error'], $results);
}

/** @return list<string> the arguments of the Complete scenario */
function completeArguments(Reservation $r, string $username): array
{
    return [(string) $r->invitationId, $r->kind->value, $r->tokenHash, $r->secret, (string) $r->accountId, $username];
}

it('refuses an oidc redeem while another session holds an active reservation', function () {
    $plain = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;
    app(InvitationService::class)->reserve($plain, '192.0.2.1');

    $results = AdvisoryBarrier::race(2, fn (int $i) => [
        'point' => 'invitation.consume', 'scenario' => 'Redeem', 'args' => [$plain, "subject-{$i}"],
    ]);

    expect(raceOutcomes($results))->toBe([InvitationNotRedeemable::class, InvitationNotRedeemable::class])
        ->and(User::query()->count())->toBe(0)
        ->and(Invitation::query()->sole()->redeemed_at)->toBeNull();
});

it('lets exactly one of two concurrent completes win', function () {
    $plain = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;
    $reservation = app(InvitationService::class)->reserve($plain, '192.0.2.1');

    $results = AdvisoryBarrier::race(2, fn (int $i) => [
        'point' => 'invitation.consume', 'scenario' => 'Complete', 'args' => completeArguments($reservation, "racer{$i}"),
    ]);

    expect(raceOutcomes($results))->toContain('ok')->toContain(InvitationNotRedeemable::class)
        ->and(User::query()->count())->toBe(1)
        ->and(User::query()->sole()->id)->toBe($reservation->accountId);
});

it('creates exactly one reservation from two concurrent reserves', function () {
    $plain = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;

    $results = AdvisoryBarrier::race(2, fn () => [
        'point' => 'invitation.reserve', 'scenario' => 'Reserve', 'args' => [$plain],
    ]);

    expect(raceOutcomes($results))->toContain('ok')->toContain(InvitationNotRedeemable::class)
        ->and(Invitation::query()->sole()->reservation_count)->toBe(1);
});

it('lets exactly one of two concurrent setups win', function () {
    // Two valid codes at once (two web processes started at the same moment):
    // the second is made directly, as SetupCode::issue() revokes the first.
    $first = (string) app(SetupCode::class)->issue(Actor::cli('test'));
    $second = InvitationService::newToken();
    (new Invitation)->forceFill([
        'token_hash' => Invitation::hashOf($second),
        'kind' => InvitationKind::Setup,
        'created_by_actor' => ['type' => 'cli', 'id' => null, 'label' => 'test'],
        'expires_at' => CarbonImmutable::now()->addDay(),
    ])->save();
    $reservations = [
        app(InvitationService::class)->reserve($first, '192.0.2.1'),
        app(InvitationService::class)->reserve($second, '192.0.2.2'),
    ];

    $results = AdvisoryBarrier::race(2, fn (int $i) => [
        'point' => 'invitation.consume', 'scenario' => 'Complete', 'args' => completeArguments($reservations[$i], "operator{$i}"),
    ]);

    expect(raceOutcomes($results))->toContain('ok')->toContain(InvitationNotRedeemable::class)
        ->and(User::query()->count())->toBe(1)
        ->and(User::query()->sole()->hasRole('operator'))->toBeTrue();
});
