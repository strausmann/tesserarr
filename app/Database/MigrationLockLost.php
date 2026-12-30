<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database;

use RuntimeException;

/** The session that held the MigrationLock is gone, and the lock with it. */
final class MigrationLockLost extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The connection that holds the migration lock was lost.');
    }
}
