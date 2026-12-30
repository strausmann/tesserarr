<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Database\BoundedProbe;
use App\Database\DatabaseFailure;
use App\Database\ProbeFailed;

// What the probe says when it could not ask the server, and whether that is
// worth another try.

/** @param  Closure(): void  $probe */
function probeFailure(Closure $probe): Throwable
{
    try {
        BoundedProbe::run($probe, 5.0);
    } catch (Throwable $failure) {
        return $failure;
    }
    throw new RuntimeException('The probe succeeded.');
}

it('waits out a probe whose process ends before it answers', function () {
    $failure = probeFailure(function (): void {
        posix_kill(posix_getpid(), SIGKILL);
    });

    expect($failure)->toBeInstanceOf(ProbeFailed::class)
        ->and(DatabaseFailure::transient($failure))->toBe('it does not answer')
        ->and(DatabaseFailure::reason($failure))->toBe('the database probe ended without an answer')
        ->and(DatabaseFailure::isDatabase($failure))->toBeTrue();
});

it('names a failure that is not of the driver by its class and does not wait', function () {
    $failure = probeFailure(function (): void {
        throw new InvalidArgumentException('host secret_host');
    });

    expect(DatabaseFailure::transient($failure))->toBeNull()
        ->and(DatabaseFailure::reason($failure))->toBe('the database probe failed with InvalidArgumentException');
});

it('gives up at once without a pipe or a process, in fixed words', function (ProbeFailed $failure, string $reason) {
    expect(DatabaseFailure::transient($failure))->toBeNull()
        ->and(DatabaseFailure::reason($failure))->toBe($reason)
        ->and(DatabaseFailure::isDatabase($failure))->toBeTrue();
})->with([
    [ProbeFailed::noPipe(), 'no pipe to a process for the database probe'],
    [ProbeFailed::noProcess(), 'no process for the database probe'],
]);
