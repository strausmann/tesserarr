<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Broadcasting\LiveDatabase;

/*
| The reads of the WebSocket server (ADR-0025): each one ends, whatever the
| database does. The reads in the tests never touch a database, so the child
| process shares nothing with the transaction of the test.
*/

/** Runs the read and answers [what it returned or threw, how long it took]. */
function timed(LiveDatabase $database, Closure $read, bool $insist = false): array
{
    $started = microtime(true);
    try {
        $answer = $database->read($read, $insist);
    } catch (RuntimeException $e) {
        $answer = $e->getMessage();
    }

    return [$answer, microtime(true) - $started];
}

it('reads in a process of its own and hands the answer back, however large', function () {
    [$answer] = timed(new LiveDatabase(apart: true), fn () => ['pid' => getmypid(), 'ids' => range(1, 100_000)]);

    expect($answer['pid'])->not->toBe(getmypid())
        ->and(count($answer['ids']))->toBe(100_000);
});

it('gives up a read that hangs, then refuses at once, and asks again when insisted', function () {
    $database = new LiveDatabase(apart: true);
    $hangs = function (): array {
        sleep(20);

        return [];
    };

    [$first, $firstTook] = timed($database, $hangs);
    [$second, $secondTook] = timed($database, fn () => ['asked']);
    [$third] = timed($database, fn () => ['asked'], insist: true);

    expect([$first, $second, $third])->toBe(['The database did not answer in time.', 'The database did not answer a moment ago.', ['asked']])
        ->and($firstTook)->toBeGreaterThanOrEqual((float) LiveDatabase::LIMIT_SECONDS)->toBeLessThan(LiveDatabase::LIMIT_SECONDS + 1.0)
        ->and($secondTook)->toBeLessThan(0.1);
});

it('names the class of a failed read, never its message', function () {
    $database = new LiveDatabase(apart: true);

    [$failed] = timed($database, fn () => throw new LogicException('address@example.invalid'));
    [$next] = timed($database, fn () => ['asked']);

    expect($failed)->toBe('The database read failed: LogicException')
        ->and($next)->toBe(['asked']);
});
