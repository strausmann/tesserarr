<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Database\Backup\PgRestore;
use App\Database\Backup\RestoreFailed;

// A failed pg_restore shows what went wrong, but no password, no connection
// data and no content of a row. pg_restore itself is replaced by a script that
// prints the given error output and ends with code 1.

/** @return list<string> the lines a failed restore hands to the command */
function restoreErrorLines(string $stderr): array
{
    $script = tempnam(sys_get_temp_dir(), 'pg-restore-');
    file_put_contents($script.'.err', $stderr);
    file_put_contents($script, "#!/bin/sh\ncat '{$script}.err' >&2\nexit 1\n");
    chmod($script, 0700);

    try {
        (new PgRestore(['username' => 'someuser', 'password' => 'hunter2-secret'], $script))->verify('/nowhere');
    } catch (RestoreFailed $failure) {
        expect($failure->getMessage())->toBe('pg_restore exited with code 1');

        return $failure->lines;
    } finally {
        @unlink($script);
        @unlink($script.'.err');
    }

    throw new RuntimeException('pg_restore did not fail');
}

it('keeps the error lines and drops the lines that quote the database', function () {
    $lines = restoreErrorLines(implode("\n", [
        'pg_restore: connecting to database for restore',
        'pg_restore: error: could not execute query: ERROR:  duplicate key value violates unique constraint "users_pkey"',
        'DETAIL:  Key (email)=(alice@example.com) already exists.',
        'CONTEXT:  COPY users, line 1: "1	alice@example.com"',
        'Command was: COPY public.users (id, email) FROM stdin;',
    ]));

    expect($lines)->toBe(['pg_restore: error: could not execute query: ERROR:  duplicate key value violates unique constraint "users_pkey"']);
});

it('masks every quoted value that is not the name of a database object', function (string $line, string $expected) {
    expect(restoreErrorLines($line))->toBe([$expected]);
})->with([
    'a row value' => [
        'pg_restore: error: COPY failed for table "users": ERROR:  invalid input syntax for type integer: "alice@example.com"',
        'pg_restore: error: COPY failed for table "users": ERROR:  invalid input syntax for type integer: "…"',
    ],
    'a value cut off by a line break' => [
        'pg_restore: error: COPY failed for table "users": ERROR:  invalid input value for enum kind: "alice',
        'pg_restore: error: COPY failed for table "users": ERROR:  invalid input value for enum kind: "…"',
    ],
    'the server and the account' => [
        'pg_restore: error: connection to server at "db.example.org" (192.0.2.10), port 5432 failed: FATAL:  password authentication failed for user "someuser"',
        'pg_restore: error: connection to server at "…" (…), port 5432 failed: FATAL:  password authentication failed for user "…"',
    ],
    'a connection string' => [
        'pg_restore: error: invalid connection option in host=db.example.org user=someuser password=hunter2-secret',
        'pg_restore: error: invalid connection option in host=… user=… password=…',
    ],
    'a connection address' => [
        'pg_restore: error: could not parse postgresql://someuser:hunter2-secret@db.example.org/app',
        'pg_restore: error: could not parse postgresql://…',
    ],
    'the password on its own' => [
        'pg_restore: error: unexpected hunter2-secret here',
        'pg_restore: error: unexpected *** here',
    ],
]);

it('hands on the last three error lines only, each of a bounded length', function () {
    $lines = restoreErrorLines(implode("\n", [
        'pg_restore: error: one',
        'pg_restore: error: two',
        'pg_restore: warning: three',
        'pg_restore: error: '.str_repeat('x', 500),
    ]));

    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toBe('pg_restore: error: two')
        ->and(mb_strwidth($lines[2]))->toBeLessThanOrEqual(200);
});

it('hands on no line when pg_restore said nothing useful', function () {
    expect(restoreErrorLines("something else\n"))->toBe([]);
});
