<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Database\DatabaseFailure;
use App\Database\MigrationLockLost;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;

// Which failure of the database is worth waiting out. Messages as libpq and
// PostgreSQL 18 write them.

it('waits for what a starting or restarting server answers', function (string $message, string $state) {
    expect(DatabaseFailure::transient(new PDOException($message)))->toBe($state);
})->with([
    ['SQLSTATE[08006] [7] could not translate host name "db" to address: Temporary failure in name resolution', 'its name does not resolve yet'],
    ['SQLSTATE[08006] [7] could not translate host name "db" to address: Name or service not known', 'its name does not resolve yet'],
    ['SQLSTATE[08006] [7] connection to server at "db", port 5432 failed: Connection refused', 'it refuses connections'],
    ['SQLSTATE[08006] [7] connection to server at "db", port 5432 failed: timeout expired', 'it refuses connections'],
    ['SQLSTATE[08006] [7] connection to server failed: FATAL:  the database system is starting up', 'it is starting up or shutting down'],
    ['SQLSTATE[08006] [7] connection to server failed: FATAL:  the database system is shutting down', 'it is starting up or shutting down'],
    ['SQLSTATE[08006] [7] connection to server failed: FATAL:  the database system is in recovery mode', 'it is starting up or shutting down'],
    ['SQLSTATE[08006] [7] connection to server failed: FATAL:  sorry, too many clients already', 'it has no free connection'],
    ['SQLSTATE[57P01]: Admin shutdown: 7 FATAL:  terminating connection due to administrator command', 'the connection was lost'],
    ['SQLSTATE[HY000]: General error: 7 server closed the connection unexpectedly', 'the connection was lost'],
    ['SQLSTATE[HY000]: General error: 7 no connection to the server', 'the connection was lost'],
    ['SQLSTATE[HY000]: General error: 7 SSL error: unexpected eof while reading', 'the connection was lost'],
    ['SQLSTATE[08006] [7] connection to server failed: FATAL:  the database system is not accepting connections', 'it is starting up or shutting down'],
    ['SQLSTATE[08006] [7] connection to server failed: FATAL:  server login has been failing, cached error: connect failed (server_login_retry)', 'it refuses connections'],
    ['SQLSTATE[08006] [7] connection to server failed: ERROR:  pgbouncer cannot connect to server', 'it refuses connections'],
    ['SQLSTATE[08P01]: <<Unknown error>>: 7 ERROR:  query_wait_timeout', 'it has no free connection'],
]);

it('takes a lost connection and a lost lock as transient', function () {
    expect(DatabaseFailure::transient(new LostConnectionException('Lost connection and no reconnector available.')))->toBe('the connection was lost')
        ->and(DatabaseFailure::transient(new MigrationLockLost))->toBe('the connection was lost');
});

it('does not wait for what will not fix itself, and names it without the details', function (string $message, string $reason) {
    $failure = new PDOException($message);

    expect(DatabaseFailure::transient($failure))->toBeNull()
        ->and(DatabaseFailure::reason($failure))->toBe($reason)
        ->and(DatabaseFailure::isDatabase($failure))->toBeTrue();
})->with([
    ['SQLSTATE[08006] [7] connection to server at "db" failed: FATAL:  password authentication failed for user "secret_user"', 'the password was not accepted'],
    ['SQLSTATE[08006] [7] connection to server failed: fe_sendauth: no password supplied', 'the password was not accepted'],
    ['SQLSTATE[08006] [7] connection to server failed: FATAL:  database "secret_db" does not exist', 'the database does not exist'],
    ['SQLSTATE[08006] [7] connection to server failed: FATAL:  role "secret_user" does not exist', 'the database role does not exist'],
    ['SQLSTATE[08006] [7] connection to server failed: FATAL:  permission denied for database "secret_db"', 'the database role lacks a permission'],
    ['SQLSTATE[42501]: Insufficient privilege: 7 ERROR:  permission denied for table users', 'the database role lacks a permission'],
    ['SQLSTATE[08006] [7] connection to server failed: FATAL:  no pg_hba.conf entry for host "192.0.2.10"', 'the server does not admit this connection'],
    ['SQLSTATE[08006] [7] something nobody listed', 'PDOException, SQLSTATE 08006'],
    ['SQLSTATE[HY000]: General error: 7 something nobody listed', 'PDOException, SQLSTATE HY000'],
    ['nothing with a code, host secret_host', 'PDOException'],
    // A pooler repeats the refusal of the server inside its own message.
    ['SQLSTATE[08006] [7] FATAL:  server login has been failing, cached error: password authentication failed (server_login_retry)', 'the password was not accepted'],
]);

it('goes by the SQLSTATE where the driver has one, whatever the language of the message', function (string $code, string $state) {
    expect(DatabaseFailure::transient(new PDOException("SQLSTATE[{$code}]: <<Unknown error>>: 7 FEHLER:  etwas")))->toBe($state);
})->with([
    ['57P01', 'the connection was lost'],
    ['57P02', 'the connection was lost'],
    ['57P03', 'it is starting up or shutting down'],
    ['53300', 'it has no free connection'],
    ['08000', 'the connection was lost'],
    ['08003', 'the connection was lost'],
]);

it('does not read the statement or its values of a query failure', function () {
    $failure = new QueryException('pgsql', 'insert into t values (?)', ['connection refused'], new PDOException('SQLSTATE[23505]: duplicate key value'));

    expect(DatabaseFailure::transient($failure))->toBeNull();
});

it('leaves a failure that is not of the database alone', function () {
    $failure = new RuntimeException('connection refused');

    expect(DatabaseFailure::transient($failure))->toBeNull()
        ->and(DatabaseFailure::isDatabase($failure))->toBeFalse();
});
