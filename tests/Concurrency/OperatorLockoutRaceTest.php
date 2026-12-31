<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Identity\AttachReason;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LinkRefused;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\Oidc\OidcProvider;
use App\Invitations\InvitationService;
use App\Models\User;
use App\Settings\Settings;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdvisoryBarrier;
use Tests\Support\DeadlockCounter;

/*
| Two administrators at the same moment (#222, ADR-0025): between them they must not leave an account without a way
| to sign in, however the two changes interleave. Both changes are made before either process counts (barrier
| `login-methods.check`); the lock of the guard (exclusive for the operator, shared for the account's own changes) and the
| lock of the account must serialise the counts, so exactly one change wins and
| one way in stays. No deadlock may be resolved by PostgreSQL on the way: a lost deadlock is retried or reported as an
| error, and either would hide a wrong lock order (tests/Support/DeadlockCounter.php).
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('personal_access_tokens')->delete();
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

it('counts the account a Plex redemption creates while an operator switches Plex off, without a deadlock', function () {
    raceTwoOperators();
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    $token = app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;
    $deadlocks = DeadlockCounter::read();

    // The redemption holds the shared lock and has checked that Plex is on when both are released: its account is
    // committed before the operator's exclusive lock is granted, so the count sees it. Without the lock the switch
    // went through and the new account had no way in (Codex review of #276).
    $results = AdvisoryBarrier::race(2, [
        ['point' => 'login-methods.check', 'scenario' => 'DisablePlex', 'args' => ['race-op-a']],
        ['point' => 'method.entered', 'scenario' => 'PlexRedeem', 'args' => [$token, '4711']],
    ]);

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and($results[1]['result']['outcome'])->toBe('ok')
        ->and($results[0]['result'])->toBe(['applied' => false, 'affected' => 1])
        ->and(app(Settings::class)->get('login.plex.enabled'))->toBeTrue()
        ->and(DeadlockCounter::read() - $deadlocks)->toBe(0, 'PostgreSQL resolved a deadlock between the redemption and the switch');
});

it('lets an operator switch Plex off while his own invitation is redeemed with Plex, without a deadlock', function () {
    [$operator] = raceTwoOperators();
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    $token = app(InvitationService::class)->issue(Actor::user($operator))->plainToken;
    $deadlocks = DeadlockCounter::read();

    // The operator holds his own row (ADR-0035); the redemption asks for that row as the issuer of the invitation.
    // It must not hold the lock of the guard by then, or the two wait for each other.
    $results = AdvisoryBarrier::race(2, [
        ['point' => 'login-methods.check', 'scenario' => 'DisablePlex', 'args' => ['race-op-a']],
        ['point' => 'invitation.consume', 'scenario' => 'PlexRedeem', 'args' => [$token, '4713']],
    ]);

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and($results[0]['result']['applied'])->toBeTrue()
        ->and($results[1]['result']['outcome'])->toBe('refused: unavailable')
        ->and(Identity::query()->count())->toBe(0)
        ->and(DeadlockCounter::read() - $deadlocks)->toBe(0, 'PostgreSQL resolved a deadlock between the switch and the redemption');
});

it('lets exactly one of linking Plex plus deleting the passkey and switching Plex off win, without a deadlock', function () {
    raceTwoOperators();
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    $account = User::factory()->create(['username' => 'race-link', 'password' => null]);
    $account->passkeys()->forceCreate(['user_id' => $account->id, 'name' => 'Phone', 'credential_id' => 'phone-'.$account->id, 'credential' => []]);
    DB::table('link_intents')->insert([
        'user_id' => $account->id, 'session_id_hash' => hash('sha256', 'race'), 'target_method' => 'plex', 'target_provider_id' => null,
        'token_hash' => hash('sha256', 'race-token'), 'expires_at' => now()->addMinutes(5),
    ]);
    $deadlocks = DeadlockCounter::read();

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'login-methods.check', 'scenario' => 'DisablePlex', 'args' => ['race-op-a']],
        ['point' => 'login-methods.check', 'scenario' => 'LinkPlexThenDeletePasskey', 'args' => ['race-link', '4712']],
    ]);

    $switched = $results[0]['result']['applied'];
    $removed = $results[1]['result']['removed'];
    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        // One of the two is refused: the account keeps a way in that works after both are done.
        ->and($switched && $removed)->toBeFalse()
        ->and(app(LoginMethodGuard::class)->methods($account->fresh()))->toBeGreaterThanOrEqual(1)
        ->and(DeadlockCounter::read() - $deadlocks)->toBe(0, 'PostgreSQL resolved a deadlock between the switch and the account');
});

it('lets an operator who switches Plex off and links Plex for himself finish, without a deadlock (Codex, #276)', function () {
    [$operator] = raceTwoOperators();
    // The setting was last written by the console: the write of the operator changes updated_by, so it takes a key-share
    // lock on his own row, and keeps it while the link of the same account asks for that row.
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    DB::table('link_intents')->insert([
        'user_id' => $operator->id, 'session_id_hash' => hash('sha256', 'race'), 'target_method' => 'plex', 'target_provider_id' => null,
        'token_hash' => hash('sha256', 'race-own'), 'expires_at' => now()->addMinutes(5),
    ]);
    $deadlocks = DeadlockCounter::read();

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'operators.check', 'scenario' => 'DisablePlexHoldingRow', 'args' => ['race-op-a']],
        ['point' => 'operators.check', 'scenario' => 'LinkPlexOwn', 'args' => ['race-op-a', '4715']],
    ]);

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and($results[0]['result']['applied'])->toBeTrue()
        // The account row first, the guard after: the link waits for the operator and then finds Plex off.
        ->and($results[1]['result'])->toBe(['linked' => false, 'reason' => LinkRefused::UNAVAILABLE])
        ->and(DeadlockCounter::read() - $deadlocks)->toBe(0, 'PostgreSQL resolved a deadlock between the switch and the link of the same person');
});

it('lets two requests of one account issue a token each, without a deadlock', function () {
    [$operator] = raceTwoOperators();
    $deadlocks = DeadlockCounter::read();

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'operators.check', 'scenario' => 'IssueTokenHoldingRow', 'args' => ['race-op-a']],
        ['point' => 'operators.check', 'scenario' => 'IssueTokenHoldingRow', 'args' => ['race-op-a']],
    ]);

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $operator->id)->count())->toBe(2)
        ->and(DeadlockCounter::read() - $deadlocks)->toBe(0, 'PostgreSQL resolved a deadlock between two token requests of one account');
});
