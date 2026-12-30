<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use App\Database\Backup\RestoreFailed;
use Illuminate\Database\Connection;
use Throwable;

/**
 * What the database in use says, read in full before the backup is loaded and
 * kept in memory (ADR-0034): the comparison does not depend on a session that
 * has to survive the load. Hashes are compared and never printed or logged.
 *
 * A database that cannot be compared (missing, without accounts, unreadable
 * content) is `unavailable` with the reason. A connection that is lost while
 * reading is not that: it stops the run.
 */
final readonly class CurrentState
{
    private function __construct(
        public ?string $unavailable,
        public AccessRecords $records,
    ) {}

    public static function unavailable(string $reason): self
    {
        return new self($reason, AccessRecords::none());
    }

    /**
     * @param  Connection|null  $db  a session on the database in use, null when none could be opened
     *
     * @throws RestoreFailed when the connection is lost while reading
     */
    public static function capture(?Connection $db): self
    {
        if ($db === null) {
            return self::unavailable('the current database could not be opened');
        }
        try {
            $schema = $db->getSchemaBuilder();
            if (! $schema->hasTable('users') || $db->table('users')->doesntExist()) {
                return self::unavailable('the current database holds no accounts');
            }

            return new self(null, AccessRecords::read($db));
        } catch (Throwable $failure) {
            try {
                $db->selectOne('select 1');
            } catch (Throwable) {
                throw new RestoreFailed('the connection to the current database was lost while reading it, run the command again');
            }

            return self::unavailable('the current database could not be read');
        }
    }
}
