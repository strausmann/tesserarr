<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| A failed job is stored with its exception. The message of a database error
| carries the statement with its values, so it is cleaned as in the log before
| it is stored.
*/

/** The exception text stored for a job that failed with $failure, through the store the queue uses. */
function storedFailure(Throwable $failure): string
{
    $uuid = app('queue.failer')->log('database', 'default', (string) json_encode(['uuid' => (string) Str::uuid()]), $failure);

    return (string) DB::table('failed_jobs')->where('uuid', $uuid)->value('exception');
}

function databaseError(string $driver, string $state): QueryException
{
    $pdo = new PDOException("SQLSTATE[{$state}]: {$driver}\nDETAIL: Key (secret)=(fixture-marker-detail) already exists.");

    return new QueryException('pgsql', 'insert into "things" ("secret") values (?)', ['fixture-marker-binding'], $pdo);
}

it('stores a failed job without the values of a database statement', function () {
    $failure = databaseError('Unique violation: 7 ERROR:  duplicate key value violates unique constraint', '23505');

    foreach ([$failure, new RuntimeException('Saving failed: '.$failure->getMessage(), 0, $failure)] as $thrown) {
        expect(storedFailure($thrown))->not->toContain('fixture-marker')
            ->toStartWith($thrown::class.': ')
            ->toContain(QueryException::class)
            ->toContain('SQLSTATE[23505]')
            ->toContain('values (?)');
    }
});

it('keeps only the code of a data error, which quotes the value', function () {
    $stored = storedFailure(databaseError('Invalid text representation: 7 ERROR:  invalid input syntax: "fixture-marker"', '22P02'));

    expect($stored)->not->toContain('fixture-marker')->toContain('SQLSTATE[22P02]')->toStartWith(QueryException::class.': ');
});

it('stores any other failure with its message and without addresses', function () {
    expect(storedFailure(new RuntimeException('no answer for sam@example.invalid')))
        ->toStartWith(RuntimeException::class.': no answer for [email] (code 0) in ');
});

it('lets the queue commands reach the failed jobs as before', function () {
    $uuid = (string) Str::uuid();
    app('queue.failer')->log('database', 'default', (string) json_encode(['uuid' => $uuid]), new RuntimeException('x'));

    expect(app('queue.failer')->ids())->toBe([$uuid])->and(app('queue.failer')->count())->toBe(1);
    $this->artisan('queue:forget', ['id' => $uuid])->assertSuccessful();
    expect(app('queue.failer')->ids())->toBe([]);
});
