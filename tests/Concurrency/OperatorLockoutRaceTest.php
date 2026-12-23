<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\AttachReason;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\Oidc\OidcProvider;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdvisoryBarrier;
use Tests\Support\DeadlockCounter;

/*
| Two administrators at the same moment (#222, ADR-0022): between them they must not leave an account without a way
| to sign in, however the two changes interleave. Both changes are made before either process counts (barrier
| `login-methods.check`); the advisory locks of the accounts must serialise the counts, so exactly one change wins and
| one way in stays. No deadlock may be resolved by PostgreSQL on the way: a lost deadlock is retried or reported as an
| error, and either would hide a wrong lock order (tests/Support/DeadlockCounter.php).
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('link_intents')->delete();
    DB::table('oidc_providers')->delete();
    DB::table('identities')->delete();
    DB::table('passkeys')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    (new RolesSeeder)->run();
});

/** @return array{User, User} two administrators who may change the providers */
function raceTwoOperators(): array
{
    return [User::factory()->operator()->create(['username' => 'race-op-a']), User::factory()->operator()->create(['username' => 'race-op-b'])];
}

function raceAccountAt(string $name, OidcProvider ...$providers): User
{
    $user = User::factory()->create(['username' => $name, 'password' => null]);
    foreach ($providers as $provider) {
        app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), $name.'-'.$provider->slug), AttachReason::Invited);
    }

    return $user;
}

it('lets exactly one of two administrators delete the two providers an account relies on, without a deadlock', function () {
    raceTwoOperators();
    $a = oidcProvider('alpha');
    $b = oidcProvider('beta');
    // Two accounts that each have exactly these two ways: whichever deletion commits first leaves each one way.
    $first = raceAccountAt('race-first', $a, $b);
    $second = raceAccountAt('race-second', $a, $b);
    $deadlocks = DeadlockCounter::read();

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'login-methods.check', 'scenario' => 'DeleteProvider', 'args' => ['race-op-a', (string) $a->id, (string) $first->id]],
        ['point' => 'login-methods.check', 'scenario' => 'DeleteProvider', 'args' => ['race-op-b', (string) $b->id, (string) $first->id]],
    ]);

    $removed = collect($results)->pluck('result.removed')->sort()->values()->all();
    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and($removed)->toBe([false, true])
        ->and(OidcProvider::query()->count())->toBe(1)
        ->and(Identity::query()->where('user_id', $first->id)->count())->toBe(1)
        ->and(Identity::query()->where('user_id', $second->id)->count())->toBe(1)
        ->and(collect($results)->pluck('result.affected')->filter()->values()->all())->toBe([2])
        ->and(DeadlockCounter::read() - $deadlocks)->toBe(0, 'PostgreSQL resolved a deadlock between the two deletions');
});

it('lets exactly one of a provider deletion and the account removing its passkey win, without a deadlock', function () {
    raceTwoOperators();
    $provider = oidcProvider('alpha');
    $account = raceAccountAt('race-ways', $provider);
    $account->passkeys()->forceCreate(['user_id' => $account->id, 'name' => 'Phone', 'credential_id' => 'phone-'.$account->id, 'credential' => []]);
    $deadlocks = DeadlockCounter::read();

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'login-methods.check', 'scenario' => 'DeleteProvider', 'args' => ['race-op-a', (string) $provider->id, (string) $account->id]],
        ['point' => 'login-methods.check', 'scenario' => 'DeletePasskey', 'args' => ['race-ways']],
    ]);

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and(collect($results)->pluck('result.removed')->sort()->values()->all())->toBe([false, true])
        // Whichever won, the account keeps one way in that works.
        ->and(app(LoginMethodGuard::class)->methods($account->fresh()))->toBe(1)
        ->and(DeadlockCounter::read() - $deadlocks)->toBe(0, 'PostgreSQL resolved a deadlock between the deletion and the passkey removal');
});

it('lets exactly one of a provider deletion and the account unlinking another identity win', function () {
    raceTwoOperators();
    $a = oidcProvider('alpha');
    $b = oidcProvider('beta');
    $account = raceAccountAt('race-ways', $a, $b);
    $deadlocks = DeadlockCounter::read();

    // The operator deletes alpha; the account unlinks its identity at beta: another row, so neither waits for the
    // other's row lock before the barrier.
    $results = AdvisoryBarrier::race(2, [
        ['point' => 'login-methods.check', 'scenario' => 'DeleteProvider', 'args' => ['race-op-a', (string) $a->id, (string) $account->id]],
        ['point' => 'login-methods.check', 'scenario' => 'UnlinkIdentity', 'args' => ['race-ways', $b->key()]],
    ]);

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and(collect($results)->pluck('result.removed')->sort()->values()->all())->toBe([false, true])
        ->and(Identity::query()->where('user_id', $account->id)->count())->toBe(1)
        ->and(DeadlockCounter::read() - $deadlocks)->toBe(0, 'PostgreSQL resolved a deadlock between the deletion and the unlink');
});
