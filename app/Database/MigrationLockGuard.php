<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database;

/**
 * Stops the migrator before its next migration once the lock of
 * tesserarr:migrate is gone (AppServiceProvider listens for MigrationStarted).
 * The application's own connection reconnects by itself between two
 * migrations, so without this they would go on without the lock.
 */
final class MigrationLockGuard
{
    private ?MigrationLock $lock = null;

    /** @param  MigrationLock|null  $lock  the lock to watch, or null to stop watching */
    public function watch(?MigrationLock $lock): void
    {
        $this->lock = $lock;
    }

    /** @throws MigrationLockLost */
    public function assertHeld(): void
    {
        if ($this->lock !== null && ! $this->lock->held()) {
            throw new MigrationLockLost;
        }
    }
}
