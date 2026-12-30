<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Support\AdvisoryBarrier;
use Tests\Support\ChildLockWait;

/*
| Two redemptions of the same invitation at the same moment (barrier
| `invitation.consume`, before the conditional UPDATE of InvitationStore):
| exactly one makes an account (Spec 9.1, "atomic redemption").
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('identities')->delete();
    DB::table('invitations')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    (new RolesSeeder)->run();
});

/** @param  list<array{exit: int|null, ok: bool, result: mixed, error: string|null, output: string}>  $results */
function outcomes(array $results): array
{
    return array_map(fn (array $r) => is_array($r['result']) ? $r['result']['outcome'] : 'error: '.$r['error'], $results);
}

it('lets exactly one of two parallel redemptions win', function () {
    $plain = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;

    $results = AdvisoryBarrier::race(2, fn (int $i) => [
        'point' => 'invitation.consume', 'scenario' => 'Redeem', 'args' => [$plain, "subject-{$i}"],
    ]);

    expect(outcomes($results))->toContain('ok')->toContain(InvitationNotRedeemable::class)
        ->and(User::query()->count())->toBe(1)
        ->and(DB::table('identities')->count())->toBe(1);
});

it('counts a factor that is confirmed while a recovery waits for the account', function () {
    $user = User::factory()->create(['username' => 'anna']);
    $user->forceFill(['two_factor_secret' => encrypt('PENDING')])->save();
    $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user);

    // Another session confirms the authenticator app: the account row is held, not committed yet.
    config(['database.connections.redeem_holder' => config('database.connections.'.config('database.default'))]);
    DB::purge('redeem_holder');
    $confirming = DB::connection('redeem_holder');
    $confirming->beginTransaction();
    try {
        $confirming->table('users')->where('id', $user->id)->update(['two_factor_confirmed_at' => now()]);
        // The barrier is bound, as the command requires, but for a point this child never reaches.
        $child = Process::path(base_path())->timeout(60)->env([
            'APP_ENV' => 'testing',
            'PGAPPNAME' => 'redeem-child',
            'TESSERARR_TEST_BARRIER' => 'advisory',
            'TESSERARR_TEST_BARRIER_POINT' => 'email.claim',
            'TESSERARR_TEST_BARRIER_KEY' => (string) crc32('redeem-child'),
        ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', 'email.claim', 'Redeem', $issued->plainToken, 'subject']);
        expect(ChildLockWait::until($confirming, 'redeem-child', fn () => $child->running(), 30))->toBeNull($child->latestOutput());
        $confirming->commit();
    } finally {
        if ($confirming->transactionLevel() > 0) {
            $confirming->rollBack();
        }
    }

    $result = $child->wait();
    expect($result->successful())->toBeTrue($result->output())
        ->and($result->output())->toContain(InvitationNotRedeemable::FACTOR_UNACKNOWLEDGED)
        ->and(DB::table('invitations')->whereNotNull('redeemed_at')->count())->toBe(0);
});
