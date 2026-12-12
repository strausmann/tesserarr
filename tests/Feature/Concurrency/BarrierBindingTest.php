<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Concurrency\AdvisoryConcurrencyBarrier;
use App\Concurrency\ConcurrencyBarrier;
use App\Concurrency\NullConcurrencyBarrier;
use Illuminate\Support\Facades\Process;
use Tests\Support\AdvisoryBarrier;
use Tests\Support\EnvSnapshot;
use Tests\Support\RaceChildFailed;
use Tests\Support\RaceTimedOut;

beforeEach(function () {
    $this->env = (new EnvSnapshot)->set([
        'TESSERARR_TEST_BARRIER' => null,
        'TESSERARR_TEST_BARRIER_POINT' => null,
        'TESSERARR_TEST_BARRIER_KEY' => null,
    ]);
});

afterEach(function () {
    $this->env->restore();
});

function resolveBarrier(): ConcurrencyBarrier
{
    app()->forgetInstance(ConcurrencyBarrier::class);

    return app(ConcurrencyBarrier::class);
}

it('binds the null barrier by default', function () {
    expect(resolveBarrier())->toBeInstanceOf(NullConcurrencyBarrier::class);
});

it('binds the advisory barrier in the testing environment when asked to', function () {
    $this->env->set([
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => 'invitation.consume',
        'TESSERARR_TEST_BARRIER_KEY' => '42',
    ]);

    expect(resolveBarrier())->toBeInstanceOf(AdvisoryConcurrencyBarrier::class);
});

it('ignores TESSERARR_TEST_BARRIER outside the testing environment', function () {
    $this->env->set([
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => 'invitation.consume',
        'TESSERARR_TEST_BARRIER_KEY' => '42',
    ]);
    app()['env'] = 'production';

    expect(resolveBarrier())->toBeInstanceOf(NullConcurrencyBarrier::class);
});

it('refuses a barrier point outside the named list', function () {
    new AdvisoryConcurrencyBarrier('invitation.anything', 42);
})->throws(InvalidArgumentException::class, 'invitation.anything');

it('does not register the race command outside the testing environment', function () {
    $result = Process::path(base_path())
        ->env(['APP_ENV' => 'production'])
        ->run([PHP_BINARY, 'artisan', 'list', '--format=json']);

    $commands = collect(json_decode($result->output(), true)['commands'])->pluck('name');

    expect($result->successful())->toBeTrue()
        ->and($commands)->not->toContain('tesserarr:test:race')
        ->and($commands)->toContain('about');
});

it('stops at the named point only and fails at once when a child passes it', function () {
    $reach = fn (string $point) => fn (int $i) => [
        'point' => 'invitation.consume',
        'scenario' => 'ReachPoint',
        'args' => [$point],
    ];

    // Named point: both children block on the advisory lock until the parent releases it.
    $results = AdvisoryBarrier::race(2, $reach('invitation.consume'));

    expect($results)->toHaveCount(2)
        ->and(array_column($results, 'ok'))->toBe([true, true])
        ->and(array_column(array_column($results, 'result'), 'barrier'))
        ->toBe([AdvisoryConcurrencyBarrier::class, AdvisoryConcurrencyBarrier::class]);

    // Any other point passes straight through: the children end without
    // waiting, which is a defect of the test, reported at once and in red.
    $started = microtime(true);

    expect(fn () => AdvisoryBarrier::race(2, $reach('invitation.reserve')))
        ->toThrow(RaceChildFailed::class, 'a child ended before the barrier');

    expect(microtime(true) - $started)->toBeLessThan(AdvisoryBarrier::TIMEOUT_SECONDS);
});

it('reports children that are still on their way at the timeout as a slow machine, after a second attempt', function () {
    // Three expected, two started: both wait at the barrier and never make
    // three. That is what a machine too slow to boot the children looks like.
    $results = fn () => AdvisoryBarrier::race(3, [
        ['point' => 'invitation.consume', 'scenario' => 'ReachPoint', 'args' => ['invitation.consume']],
        ['point' => 'invitation.consume', 'scenario' => 'ReachPoint', 'args' => ['invitation.consume']],
    ], timeout: 2.0, skipWhenSlow: false);

    expect($results)->toThrow(RaceTimedOut::class, 'machine under load');
    expect($results)->toThrow(RaceTimedOut::class, 'attempt 2: 2 of 3 at the barrier');
    expect($results)->toThrow(RaceTimedOut::class, 'booted after');
});

it('passes arguments that start with a dash to the children', function () {
    // Task review I2: a token is base64url and starts with "-" one time in
    // 64; without `--` the console read it as an option and the child ended
    // before the barrier.
    $results = AdvisoryBarrier::race(2, fn (int $i) => [
        'point' => 'invitation.consume', 'scenario' => 'ReachPoint', 'args' => ['invitation.consume', '-Wdash-token'],
    ]);

    expect(array_column($results, 'ok'))->toBe([true, true]);
});
