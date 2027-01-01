<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\SessionAuthContext;
use App\Mfa\SignInEpoch;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
| A request that started before another one and ends after it (the live reload beside a confirmation, ADR-0043). It
| stands at the door, after it read the session, while the other one runs whole. Real processes.
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    foreach (['sessions', 'cache', 'passkeys', 'model_has_roles', 'users'] as $table) {
        DB::table($table)->delete();
    }
    (new RolesSeeder)->run();
});

/** @return array{0: User, 1: string, 2: string, 3: string} the account, its TOTP secret, the session id, the CSRF token */
function signedInWithTwoFactors(): array
{
    $user = User::factory()->create(['username' => 'race-session']);
    $secret = withConfirmedTotp($user);
    config(['session.driver' => 'database', 'cache.default' => 'database']);
    app('session')->forgetDrivers();
    $session = app('session')->driver();
    $session->start();
    $session->put(Auth::guard('web')->getName(), $user->id);
    SessionAuthContext::password($user)->withSecondFactor()->store($session);
    SignInEpoch::remember($session, $user);
    $session->save();

    return [$user, $secret, $session->getId(), $session->token()];
}

/**
 * Holds $held at the door, runs $during whole, then lets $held finish.
 *
 * @param  list<string>  $held  arguments of SessionRequest
 * @param  list<string>  $during
 * @return array{array<string, mixed>, array<string, mixed>}
 */
function duringARunningRequest(array $held, array $during): array
{
    $key = crc32('session-save-race');
    config(['database.connections.race_lock' => config('database.connections.'.config('database.default'))]);
    $lock = DB::connection('race_lock');
    $lock->select('select pg_advisory_lock(?)', [$key]);
    $start = fn (string $point, array $arguments) => Process::path(base_path())->timeout(90)->env([
        'APP_ENV' => 'testing',
        'SESSION_DRIVER' => 'database',
        'CACHE_STORE' => 'database',
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => $point,
        'TESSERARR_TEST_BARRIER_KEY' => (string) $key,
    ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', $point, 'SessionRequest', ...$arguments]);
    $answer = function ($process): array {
        $result = $process->wait();
        $lines = array_values(array_filter(explode("\n", trim($result->output()))));
        $decoded = json_decode((string) end($lines), true);
        expect($decoded['ok'] ?? false)->toBeTrue($result->output().$result->errorOutput());

        return (array) $decoded['result'];
    };

    try {
        $first = $start('mfa.door', $held);
        $deadline = microtime(true) + 30;
        while ((int) $lock->scalar("select count(*) from pg_locks where locktype = 'advisory' and not granted") < 1 && $first->running() && microtime(true) < $deadline) {
            usleep(20_000);
        }
        expect($first->running())->toBeTrue('the first request did not stop at the door');
        // A point this request never reaches.
        $second = $answer($start('account.remove', $during));
    } finally {
        $lock->select('select pg_advisory_unlock(?)', [$key]);
    }
    $results = [$answer($first), $second];
    $lock->disconnect();

    return $results;
}

/** The stored session $id, read like a next request does. */
function storedSession(string $id): array
{
    app('session')->forgetDrivers();
    $store = app('session')->driver();
    $store->setId($id);
    $store->start();

    return $store->all();
}

it('keeps the passkey challenge when a request that ran beside it ends later', function () {
    [$user, , $id] = signedInWithTwoFactors();
    registerPasskeyFor($user);

    [$reload, $options] = duringARunningRequest(
        [$id, 'GET', '/confirmation/link_identity'],
        [$id, 'GET', '/confirmation/link_identity/passkey/options'],
    );

    expect([$reload['status'], $options['status']])->toBe([200, 200])
        ->and(storedSession($id)['confirmation']['passkey_options']['link_identity'] ?? null)->toBeString();
});

it('keeps the confirmation and its new session id when a request that ran beside it ends later', function () {
    [, $secret, $id, $token] = signedInWithTwoFactors();

    [$reload, $confirmed] = duringARunningRequest(
        [$id, 'GET', '/confirmation/link_identity'],
        [$id, 'POST', '/confirmation/link_identity/totp', $token, json_encode(['code' => totpCode($secret)])],
    );

    expect($confirmed['status'])->toBe(200)
        ->and($confirmed['session'])->not->toBe($id)
        ->and(storedSession((string) $confirmed['session'])['confirmation']['proofs'] ?? [])->toHaveKey('link_identity')
        // The late answer of the other request leaves the new cookie alone, and nothing lives under the old id.
        ->and($reload['status'])->toBe(200)
        ->and($reload['session'])->toBeNull()
        ->and(DB::table('sessions')->where('id', $id)->exists())->toBeFalse();
});
