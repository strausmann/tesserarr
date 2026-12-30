<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database;

use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * Says what a failure of the database is, in fixed words: the messages of the
 * driver name the host, the user and the database, so they are never passed on.
 *
 * Only what is listed here is waited out, the answers of a server that is
 * starting, restarting or not reachable yet, told by the SQLSTATE where the
 * driver has one and else by the English message. Everything else (a wrong password,
 * a missing database, a missing permission, anything unknown) will not fix
 * itself and ends the run at once.
 */
final class DatabaseFailure
{
    private const LOST = 'the connection was lost';

    private const STARTING = 'it is starting up or shutting down';

    private const REFUSING = 'it refuses connections';

    private const FULL = 'it has no free connection';

    private const SILENT = 'it does not answer';

    /**
     * SQLSTATE => state. PDO reports it for a statement only: every failure to
     * connect carries 08006, a wrong password like a starting server, so the
     * message has to decide there (TRANSIENT).
     */
    private const CODES = [
        '08000' => self::LOST,
        '08003' => self::LOST,
        '53300' => self::FULL,
        '57P01' => self::LOST,
        '57P02' => self::LOST,
        '57P03' => self::STARTING,
    ];

    /** state => what the English message of libpq, PostgreSQL or PgBouncer contains, in lower case */
    private const TRANSIENT = [
        'its name does not resolve yet' => ['could not translate host name'],
        self::SILENT => [BoundedProbe::SILENT],
        self::STARTING => ['the database system is starting up', 'the database system is shutting down', 'the database system is in recovery mode', 'the database system is not yet accepting connections', 'the database system is not accepting connections'],
        self::REFUSING => ['connection refused', 'no route to host', 'network is unreachable', 'timeout expired', 'connection timed out', 'server login has been failing', 'pgbouncer cannot connect to server'],
        self::FULL => ['too many clients', 'remaining connection slots', 'query_wait_timeout'],
        self::LOST => ['terminating connection due to administrator command', 'terminating connection because of crash', 'server closed the connection unexpectedly', 'no connection to the server', 'connection reset by peer', 'broken pipe', 'ssl syscall error', 'ssl connection has been closed', 'unexpected eof', 'eof detected'],
    ];

    /** The state worth waiting for, or null when waiting does not help. */
    public static function transient(Throwable $failure): ?string
    {
        if ($failure instanceof ProbeFailed) {
            return $failure->transient ? self::SILENT : null;
        }
        if ($failure instanceof LostConnectionException || $failure instanceof MigrationLockLost) {
            return self::LOST;
        }
        $message = self::message($failure);
        // A pooler repeats the server's refusal inside its own message.
        if ($message === null || self::permanent($message) !== null) {
            return null;
        }
        $code = self::sqlstate($failure);
        if ($code !== null && isset(self::CODES[$code])) {
            return self::CODES[$code];
        }
        foreach (self::TRANSIENT as $state => $signs) {
            foreach ($signs as $sign) {
                if (str_contains($message, $sign)) {
                    return $state;
                }
            }
        }

        return null;
    }

    public static function isDatabase(Throwable $failure): bool
    {
        return $failure instanceof LostConnectionException
            || $failure instanceof MigrationLockLost
            || $failure instanceof ProbeFailed
            || self::message($failure) !== null;
    }

    /** Why the database cannot be used; of the message and its parts only the SQLSTATE is passed on. */
    public static function reason(Throwable $failure): string
    {
        if ($failure instanceof ProbeFailed) {
            return $failure->getMessage();
        }
        $known = self::permanent(self::message($failure) ?? '') ?? self::transient($failure);
        if ($known !== null) {
            return $known;
        }
        $code = self::sqlstate($failure);

        return $code === null ? $failure::class : sprintf('%s, SQLSTATE %s', $failure::class, $code);
    }

    /** What will not fix itself, in fixed words, or null. */
    private static function permanent(string $message): ?string
    {
        return match (true) {
            str_contains($message, 'password authentication failed'), str_contains($message, 'no password supplied') => 'the password was not accepted',
            str_contains($message, 'no pg_hba.conf entry') => 'the server does not admit this connection',
            preg_match('/role "[^"]*" does not exist/', $message) === 1 => 'the database role does not exist',
            preg_match('/database "[^"]*" does not exist/', $message) === 1 => 'the database does not exist',
            str_contains($message, 'permission denied') => 'the database role lacks a permission',
            default => null,
        };
    }

    /** The five characters of the driver's SQLSTATE, or null. */
    private static function sqlstate(Throwable $failure): ?string
    {
        $cause = $failure instanceof QueryException ? $failure->getPrevious() : $failure;
        if (! $cause instanceof PDOException) {
            return null;
        }
        $code = $cause->errorInfo[0] ?? null;
        if (! is_string($code) && preg_match('/^SQLSTATE\[([0-9A-Z]{5})\]/', $cause->getMessage(), $found) === 1) {
            $code = $found[1];
        }

        return is_string($code) && preg_match('/^[0-9A-Z]{5}$/', $code) === 1 ? $code : null;
    }

    /**
     * The message of the driver in lower case. Of a QueryException only the
     * driver's part: its own message also carries the statement and its values.
     */
    private static function message(Throwable $failure): ?string
    {
        $cause = $failure instanceof QueryException ? $failure->getPrevious() : $failure;

        return $cause instanceof PDOException ? strtolower($cause->getMessage()) : null;
    }
}
