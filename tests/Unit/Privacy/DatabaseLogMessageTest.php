<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Privacy\RedactEmailsProcessor;
use Illuminate\Database\QueryException;
use Monolog\Level;
use Monolog\LogRecord;

/*
| The message of a database error carries the statement with its values, and
| PostgreSQL repeats values in its DETAIL line. Neither reaches a log.
*/

function loggedAs(Throwable $e, ?string $message = null): string
{
    $record = new LogRecord(new DateTimeImmutable, 'test', Level::Error, $message ?? $e->getMessage(), ['exception' => $e]);
    $done = (new RedactEmailsProcessor)($record);

    return json_encode([$done->message, $done->context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

function queryFailure(string $driverMessage, string $state): QueryException
{
    $pdo = new PDOException("SQLSTATE[{$state}]: {$driverMessage}");

    return new QueryException('pgsql', 'insert into "things" ("secret") values (?)', ['fixture-marker-binding'], $pdo);
}

it('keeps the statement and drops its values and the detail of the server', function () {
    $failure = queryFailure("Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"things_secret\"\nDETAIL:  Key (secret)=(fixture-marker-detail) already exists.", '23505');

    $logged = loggedAs($failure);

    expect($logged)->not->toContain('fixture-marker')
        ->toContain('things_secret')
        ->toContain('values (?)')
        ->toContain('SQLSTATE[23505]');
});

it('drops the whole server text of a data error, which quotes the value', function () {
    $failure = queryFailure('Invalid text representation: 7 ERROR:  invalid input syntax for type bigint: "fixture-marker-value"', '22P02');

    expect(loggedAs($failure))->not->toContain('fixture-marker')->toContain('SQLSTATE[22P02]');
});

it('cleans an exception that wraps a database error and repeats its message', function () {
    $inner = queryFailure("Unique violation: 7 ERROR:  duplicate key\nDETAIL:  Key (secret)=(fixture-marker-detail) already exists.", '23505');
    $outer = new RuntimeException('Saving failed: '.$inner->getMessage(), 0, $inner);

    expect(loggedAs($outer))->not->toContain('fixture-marker')->toContain('Saving failed: SQLSTATE[23505]');
});

it('leaves other messages as they are', function () {
    expect(loggedAs(new RuntimeException("first line\nsecond line")))->toContain('second line');
});

it('takes nothing from the message of a query error, also when its cause names no SQLSTATE', function () {
    $pdo = new PDOException("server closed the connection unexpectedly\nDETAIL: fixture-marker-detail");
    $failure = new QueryException('pgsql', 'insert into "things" ("secret") values (?)', ['fixture-marker-binding'], $pdo);
    $outer = new RuntimeException('Saving failed: '.$failure->getMessage(), 0, $failure);

    foreach ([loggedAs($failure), loggedAs($outer)] as $logged) {
        expect($logged)->not->toContain('fixture-marker')
            ->toContain('server closed the connection unexpectedly')
            ->toContain('values (?)');
    }
});

it('cuts a repeated statement that is no longer the whole message', function () {
    $failure = queryFailure('Unique violation: 7 ERROR:  duplicate key', '23505');
    $shortened = 'failed (Connection: pgsql, SQL: insert into "things" values (fixture-marker-part';

    expect(loggedAs($failure, $shortened))->not->toContain('fixture-marker')->toContain('failed');
});

it('leaves a line that only talks about a statement as written', function (string $line) {
    $record = new LogRecord(new DateTimeImmutable, 'access', Level::Info, $line);

    expect((new RedactEmailsProcessor)($record)->message)->toBe($line);
})->with([
    'a data error code in a user agent' => ['192.0.2.1 - - "GET / HTTP/1.1" 200 5 "-" "SQLSTATE[22P02] agent" tail'],
    'a statement in a path' => ['192.0.2.1 - - "GET /x (Connection: a, SQL: b) HTTP/1.1" 404 5 "-" "-"'],
]);
