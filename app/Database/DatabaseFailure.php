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
 * starting, restarting or not reachable yet. Everything else (a wrong password,
 * a missing database, a missing permission, anything unknown) will not fix
 * itself and ends the run at once.
 */
final class DatabaseFailure
{
    private const LOST = 'the connection was lost';

    /** state => what the message of libpq or PostgreSQL contains, in lower case */
    private const TRANSIENT = [
        'its name does not resolve yet' => ['could not translate host name'],
        'it is starting up or shutting down' => ['the database system is starting up', 'the database system is shutting down', 'the database system is in recovery mode', 'the database system is not yet accepting connections'],
        'it refuses connections' => ['connection refused', 'no route to host', 'network is unreachable', 'timeout expired', 'connection timed out'],
        'it has no free connection' => ['too many clients', 'remaining connection slots'],
        self::LOST => ['terminating connection due to administrator command', 'terminating connection because of crash', 'server closed the connection unexpectedly', 'no connection to the server', 'connection reset by peer', 'broken pipe', 'ssl syscall error', 'ssl connection has been closed', 'eof detected'],
    ];

    /** The state worth waiting for, or null when waiting does not help. */
    public static function transient(Throwable $failure): ?string
    {
        if ($failure instanceof LostConnectionException || $failure instanceof MigrationLockLost) {
            return self::LOST;
        }
        $message = self::message($failure);
        if ($message === null) {
            return null;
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
            || self::message($failure) !== null;
    }

    /** Why the database cannot be used, without anything taken from the message. */
    public static function reason(Throwable $failure): string
    {
        $message = self::message($failure) ?? '';

        return match (true) {
            str_contains($message, 'password authentication failed'), str_contains($message, 'no password supplied') => 'the password was not accepted',
            str_contains($message, 'no pg_hba.conf entry') => 'the server does not admit this connection',
            preg_match('/role "[^"]*" does not exist/', $message) === 1 => 'the database role does not exist',
            preg_match('/database "[^"]*" does not exist/', $message) === 1 => 'the database does not exist',
            str_contains($message, 'permission denied') => 'the database role lacks a permission',
            default => self::transient($failure) ?? $failure::class,
        };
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
