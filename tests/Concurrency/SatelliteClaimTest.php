<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Support\AdvisoryBarrier;

/*
| Two claim calls of one satellite at the same moment (task 18, Spec 16.2):
| both start their transaction at the barrier `satellite.claim` and are
| released together. FOR UPDATE SKIP LOCKED hands out each queued job to
| exactly one of them, and the second caller does not wait for the first.
*/

afterEach(function () {
    DB::table('satellite_jobs')->delete();
    DB::table('satellites')->delete();
});

function queuedJobs(Satellite $satellite, int $count): void
{
    foreach (range(1, $count) as $_) {
        SatelliteJob::query()->forceCreate(['satellite_id' => $satellite->id, 'type' => JobType::Probe, 'payload' => [], 'status' => JobStatus::Queued]);
    }
}

function racers(Satellite $satellite): array
{
    return AdvisoryBarrier::race(2, fn () => ['point' => 'satellite.claim', 'scenario' => 'ClaimJob', 'args' => [(string) $satellite->id]]);
}

it('gives one queued job to exactly one of two simultaneous claims', function () {
    $satellite = Satellite::query()->create(['name' => 'Race NAS']);
    queuedJobs($satellite, 1);

    $results = racers($satellite);

    $got = array_values(array_filter(array_column(array_column($results, 'result'), 'job')));
    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and($got)->toHaveCount(1)
        ->and(SatelliteJob::query()->where('status', 'claimed')->count())->toBe(1)
        ->and(SatelliteJob::query()->where('status', 'queued')->count())->toBe(0);
});

it('gives two queued jobs to two simultaneous claims, one each, and neither waits for the other', function () {
    $satellite = Satellite::query()->create(['name' => 'Race NAS']);
    queuedJobs($satellite, 2);

    $results = racers($satellite);

    $got = array_column(array_column($results, 'result'), 'job');
    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and($got)->each->not->toBeNull()
        ->and(array_unique($got))->toHaveCount(2)
        ->and(SatelliteJob::query()->where('status', 'claimed')->count())->toBe(2);
});

it('does not hand a job of one satellite to a claim of another', function () {
    $mine = Satellite::query()->create(['name' => 'Race NAS']);
    $other = Satellite::query()->create(['name' => 'Other NAS']);
    queuedJobs($other, 1);

    $results = racers($mine);

    expect(array_column(array_column($results, 'result'), 'job'))->toBe([null, null])
        ->and(SatelliteJob::query()->where('status', 'queued')->count())->toBe(1);
});

it('passes a job that another claim has locked, instead of waiting for it', function () {
    // The first job is held by a claim that has not finished (a row lock on its own
    // connection). FOR UPDATE SKIP LOCKED goes on to the next job; a plain FOR UPDATE
    // would wait here until the first claim ends, which is never.
    $satellite = Satellite::query()->create(['name' => 'Race NAS']);
    queuedJobs($satellite, 2);
    [$first, $second] = SatelliteJob::query()->orderBy('id')->pluck('id')->all();

    config(['database.connections.claim_holder' => config('database.connections.'.config('database.default'))]);
    $holder = DB::connection('claim_holder');
    $holder->beginTransaction();
    $holder->select('select id from satellite_jobs where id = ? for update', [$first]);

    try {
        $child = Process::path(base_path())->timeout(60)->env([
            'APP_ENV' => 'testing',
            'TESSERARR_TEST_BARRIER' => 'advisory',
            'TESSERARR_TEST_BARRIER_POINT' => 'satellite.claim',
            // A key nobody holds: the barrier lets the child straight through.
            'TESSERARR_TEST_BARRIER_KEY' => (string) random_int(1_000_000, 2_000_000_000),
        ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', 'satellite.claim', 'ClaimJob', (string) $satellite->id]);

        $deadline = microtime(true) + 30;
        while ($child->running() && microtime(true) < $deadline) {
            usleep(50_000);
        }
        $waiting = $child->running();
        if ($waiting) {
            $child->stop(1);
        }
    } finally {
        $holder->rollBack();
    }

    expect($waiting)->toBeFalse('the claim waited for a job another claim holds')
        ->and(json_decode(trim($child->output()), true)['result'] ?? null)->toBe(['job' => $second]);
});
