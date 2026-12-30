<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database;

use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * A PostgreSQL session advisory lock. `migrate --isolated` cannot take this
 * role: its lock lives in the cache table the first migration creates, so it
 * fails on a fresh installation with the database cache store. The lock falls
 * by itself when the session ends.
 *
 * Advisory locks belong to one database. The connection given here points at
 * the `postgres` maintenance database, so tesserarr:migrate and
 * tesserarr:restore exclude each other while a restore renames databases; the
 * second key keeps instances on one server apart.
 */
final class PostgresMigrationLock implements MigrationLock
{
    /** "tesserarr:migrate" as a fixed 32-bit number. */
    public const KEY = 1_952_805_747;

    public function __construct(private readonly ConnectionInterface $connection, private readonly string $database) {}

    /**
     * Polls pg_try_advisory_lock instead of waiting in pg_advisory_lock with a
     * lock_timeout: a timeout error would abort an enclosing transaction.
     */
    public function acquire(int $timeoutSeconds): bool
    {
        $deadline = microtime(true) + max(1, $timeoutSeconds);
        do {
            $row = $this->connection->selectOne('select pg_try_advisory_lock(?, hashtext(?)) as locked', [self::KEY, $this->database]);
            if ((bool) ($row->locked ?? false)) {
                return true;
            }
            usleep(200_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    /**
     * The connection has no reconnector, so a statement that succeeds ran in
     * the session that took the lock.
     */
    public function held(): bool
    {
        try {
            $this->connection->select('select 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function release(): void
    {
        $this->connection->select('select pg_advisory_unlock(?, hashtext(?))', [self::KEY, $this->database]);
    }
}
