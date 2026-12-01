<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\PlaceholderHash;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/*
| Measurements of time, run nightly (group `timing`, excluded in phpunit.xml).
| The hard gate in every run is the spy test in PasswordLoginTest ("calls
| Hash::check exactly once when no user matches"); these check that the
| timebox really hides the difference at production cost (D7/S8): self-relative
| (the medians differ by at most 10 % of the median), both cases alternating
| in one process, the headroom derived from the measured hash time.
|
| The suite runs with BCRYPT_ROUNDS=4 and a 1 ms timebox (phpunit.xml). Here
| the hasher is made again with cost 12 and the timebox set to its default;
| `hashing.bcrypt.rounds` only acts on hashes made afterwards, so the fixture
| password and the placeholder are made here, and their cost is checked.
*/

const PRODUCTION_ROUNDS = 12;

beforeEach(function () {
    Hash::forgetDrivers();
    config([
        'hashing.bcrypt.rounds' => PRODUCTION_ROUNDS,
        'auth.timebox_duration' => PlaceholderHash::TIMEBOX_DEFAULT_MS * 1000,
    ]);
    Cache::forget(PlaceholderHash::CACHE_KEY);

    $this->user = User::factory()->create([
        'username' => 'sam',
        'password' => Hash::make('the-right-password', ['rounds' => PRODUCTION_ROUNDS]),
    ]);
    $this->placeholder = app(PlaceholderHash::class)->value();

    expect(password_get_info($this->user->refresh()->password)['options']['cost'])->toBe(PRODUCTION_ROUNDS)
        ->and(password_get_info($this->placeholder)['options']['cost'])->toBe(PRODUCTION_ROUNDS);
});

/** Seconds one failed sign-in takes, measured around the request. */
function failedSignInSeconds(string $login, string $password): float
{
    test()->flushSession();
    $start = hrtime(true);
    test()->post(route('login.store'), ['login' => $login, 'password' => $password])->assertSessionHasErrors('login');

    return (hrtime(true) - $start) / 1e9;
}

/** @param  list<float>  $values */
function median(array $values): float
{
    sort($values);
    $n = count($values);

    return $n % 2 === 1 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
}

it('takes at least the timebox for unknown login and wrong password', function () {
    $timebox = config('auth.timebox_duration') / 1e6;

    expect(failedSignInSeconds('nobody', 'whatever'))->toBeGreaterThanOrEqual($timebox)
        ->and(failedSignInSeconds('nobody@example.org', 'whatever'))->toBeGreaterThanOrEqual($timebox)
        ->and(failedSignInSeconds('sam', 'a-wrong-password'))->toBeGreaterThanOrEqual($timebox);
})->group('timing');

it('keeps the median difference between unknown login and wrong password within 10 % of the median over 30 runs', function () {
    $unknown = [];
    $wrong = [];
    for ($i = 0; $i < 30; $i++) {
        // Alternating, so a slower moment of the machine meets both.
        $unknown[] = failedSignInSeconds("nobody{$i}", 'whatever');
        $wrong[] = failedSignInSeconds('sam', "wrong-{$i}");
        $this->travel(4)->minutes(); // past the throttles of one name (5 a minute, 20 an hour)
    }

    $all = median([...$unknown, ...$wrong]);

    expect(abs(median($unknown) - median($wrong)))->toBeLessThanOrEqual(0.1 * $all);
})->group('timing');

it('has a timebox of at least 1.25 times the measured hash time', function () {
    $times = [];
    for ($i = 0; $i < 7; $i++) {
        $start = hrtime(true);
        Hash::check('whatever', $this->placeholder);
        $times[] = (hrtime(true) - $start) / 1e9;
    }

    expect(config('auth.timebox_duration') / 1e6)->toBeGreaterThanOrEqual(1.25 * median($times));
})->group('timing');
