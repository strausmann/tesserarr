<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Roles;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mfa\SessionAuthContext;
use App\Mfa\SignInEpoch;
use App\Models\User;
use App\Settings\Settings;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
| A recovery waits for the second factor (ADR-0037). "That was not me" and the sign-in with the noted way take the
| row of the account one after the other, whichever comes first; and two requests of the session that proves the new
| way at the same moment both stay signed in. Real processes, each with a connection of its own.
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    foreach (['sessions', 'cache', 'app_settings', 'invitations', 'identities', 'oidc_providers', 'model_has_roles', 'users'] as $table) {
        DB::table($table)->delete();
    }
    (new RolesSeeder)->run();
});

/** An account with an authenticator app and a Plex link, whose password waits as the new way of a recovery. */
function accountWithAWaitingPassword(): User
{
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'race-answer']);
    $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => 'race-4711', 'email' => null]);
    withConfirmedTotp($user);
    $user->forceFill(['recovery_review_at' => now(), 'recovery_pending' => ['way' => 'password', 'id' => null]])->save();

    return $user->fresh();
}

/**
 * Starts $held, waits until it stands at its barrier point, then starts $second and lets $held go once $until is
 * true (by default: $second waits for a row).
 *
 * @param  array{point: string, command: list<string>}  $held
 * @param  list<string>  $second
 * @param  array<string, string>  $env
 * @return array{array<string, mixed>, array<string, mixed>, bool}
 */
function oneAfterTheOther(array $held, array $second, array $env = [], bool $secondWaits = true): array
{
    $key = crc32('recovery-answer-race');
    config(['database.connections.race_lock' => config('database.connections.'.config('database.default'))]);
    $lock = DB::connection('race_lock');
    $lock->select('select pg_advisory_lock(?)', [$key]);
    $start = fn (string $point, array $command) => Process::path(base_path())->timeout(90)->env($env + [
        'APP_ENV' => 'testing',
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => $point,
        'TESSERARR_TEST_BARRIER_KEY' => (string) $key,
    ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', $point, ...$command]);
    $waiting = fn (string $type) => (int) $lock->scalar("select count(*) from pg_locks where locktype {$type} 'advisory' and not granted");
    $answer = function ($process): array {
        $result = $process->wait();
        $lines = array_values(array_filter(explode("\n", trim($result->output()))));
        $decoded = json_decode((string) end($lines), true);
        expect($decoded['ok'] ?? false)->toBeTrue($result->output().$result->errorOutput());

        return (array) $decoded['result'];
    };

    try {
        $first = $start($held['point'], $held['command']);
        $deadline = microtime(true) + 30;
        while ($waiting('=') < 1 && $first->running() && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $stood = $waiting('=') >= 1;
        $other = $start('account.remove', $second);
        $deadline = microtime(true) + 30;
        while ($other->running() && ($secondWaits ? $waiting('<>') < 1 : true) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $waited = $other->running() && $waiting('<>') >= 1;
    } finally {
        $lock->select('select pg_advisory_unlock(?)', [$key]);
    }

    $results = [$answer($first), $answer($other), $stood && ($waited === $secondWaits)];
    $lock->disconnect();

    return $results;
}

it('refuses the sign-in with the noted way that comes while "that was not me" removes it', function () {
    $user = accountWithAWaitingPassword();

    [$rejected, $signIn, $forced] = oneAfterTheOther(
        ['point' => 'recovery.rejecting', 'command' => ['AnswerRecovery', (string) $user->id, 'reject']],
        ['AnswerRecovery', (string) $user->id, 'sign-in'],
    );

    expect($forced)->toBeTrue('the sign-in did not wait at the row of the account')
        ->and($rejected)->toBe(['ended' => false, 'done' => true])
        ->and($signIn['refused'])->not->toBeNull()
        ->and($user->fresh()?->password)->toBeNull();
});

it('takes no "that was not me" from a session the proven new way has just ended', function () {
    $user = accountWithAWaitingPassword();

    [$proved, $rejected, $forced] = oneAfterTheOther(
        ['point' => 'recovery.switching', 'command' => ['AnswerRecovery', (string) $user->id, 'prove']],
        ['AnswerRecovery', (string) $user->id, 'reject'],
    );

    expect($forced)->toBeTrue('"that was not me" did not wait at the row of the account')
        ->and($proved)->toBe(['ended' => false, 'done' => true])
        ->and($rejected)->toBe(['ended' => true, 'done' => false])
        ->and($user->fresh()?->password)->not->toBeNull()
        ->and($user->fresh()?->recovery_pending)->toBeNull();
});

it('keeps both of two parallel requests of the session that proves the new way signed in', function () {
    $user = accountWithAWaitingPassword();
    config(['session.driver' => 'database', 'cache.default' => 'database']);
    $session = app('session')->driver('database');
    $session->start();
    $session->put(Auth::guard('web')->getName(), $user->id);
    SessionAuthContext::password($user)->withSecondFactor()->store($session);
    SignInEpoch::remember($session, $user);
    $session->save();
    $id = $session->getId();
    $env = ['SESSION_DRIVER' => 'database', 'CACHE_STORE' => 'database'];

    // The first request has passed the sign-out check and stands at the door; the second runs whole and switches.
    [$held, $switching] = oneAfterTheOther(
        ['point' => 'mfa.door', 'command' => ['VisitSignedIn', $id]],
        ['VisitSignedIn', $id],
        $env,
        secondWaits: false,
    );

    expect($user->fresh()?->recovery_pending)->toBeNull()
        ->and([$switching['status'], $held['status']])->toBe([200, 200])
        // The browser keeps whichever answer arrives last: both have to name a session that still signs in.
        ->and($held['session'])->toBe($id)
        ->and($switching['session'])->toBe($id);

    $next = Process::path(base_path())->timeout(90)->env($env + [
        'APP_ENV' => 'testing',
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => 'account.remove',
        'TESSERARR_TEST_BARRIER_KEY' => '1',
    ])->run([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', 'account.remove', 'VisitSignedIn', $id]);
    $lines = array_values(array_filter(explode("\n", trim($next->output()))));
    expect(json_decode((string) end($lines), true)['result']['status'] ?? null)->toBe(200, $next->output().$next->errorOutput());
});

/** An account whose only way is a Plex link that waits for a factor it does not have: no way in today. */
function accountWithAWaitingPlexLink(): User
{
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    User::factory()->operator()->create(['username' => 'race-op']);
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'race-window', 'password' => null]);
    $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => 'race-waiting', 'email' => null])
        ->forceFill(['requires_own_factor' => true])->save();

    return $user->fresh();
}

it('refuses to switch Plex off for an account that gets its first way while the switch is under way', function (string $how) {
    $user = accountWithAWaitingPlexLink();
    $second = $how === 'a second factor'
        ? ['ConfirmFactor', (string) $user->id]
        : ['PlexRedeem', app(InvitationService::class)->issue(Actor::cli('test'), InvitationKind::Recovery, $user)->plainToken, 'race-new'];

    // The operator has made the change and has not counted yet; the account gets its way and commits.
    [$switch, $other, $forced] = oneAfterTheOther(
        ['point' => 'login-methods.check', 'command' => ['DisablePlex', 'race-op']],
        $second,
        secondWaits: false,
    );

    expect($forced)->toBeTrue('the account did not get its way while the operator was held')
        ->and($other['outcome'] ?? $other['confirmed'])->toBeIn(['ok', true])
        ->and($switch)->toBe(['applied' => false, 'affected' => 1])
        ->and(app(Settings::class)->get('login.plex.enabled'))->toBeTrue();
})->with(['a second factor', 'a recovery link redeemed with Plex']);

it('refuses to switch a provider off for an account that allows its link again while the switch is under way', function () {
    User::factory()->operator()->create(['username' => 'race-op']);
    $provider = oidcProvider('race');
    // A recovery switched the link off; the password is the way of the account.
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'race-allow']);
    $identity = $user->identities()->create(['method' => 'oidc', 'provider_key' => $provider->key(), 'subject' => 'race-allow', 'email' => null]);
    $identity->forceFill(['disabled_at' => now()])->save();

    // The operator has made the change and has not counted yet; the holder swaps the password for the link.
    [$switch, $other, $forced] = oneAfterTheOther(
        ['point' => 'login-methods.check', 'command' => ['DisableProvider', 'race-op', (string) $provider->getKey()]],
        ['AllowAgainAndRemovePassword', (string) $user->id, (string) $identity->getKey()],
        secondWaits: false,
    );

    expect($forced)->toBeTrue('the holder did not swap the ways while the operator was held')
        ->and($other['swapped'])->toBeTrue()
        ->and($switch)->toBe(['applied' => false, 'affected' => 1])
        ->and($provider->fresh()?->enabled)->toBeTrue();
});
