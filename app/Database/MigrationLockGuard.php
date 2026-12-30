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

    private bool $started = false;

    /** @param  MigrationLock|null  $lock  the lock to watch, or null to stop watching */
    public function watch(?MigrationLock $lock): void
    {
        $this->lock = $lock;
        if ($lock !== null) {
            $this->started = false;
        }
    }

    /**
     * Called before each migration runs.
     *
     * @throws MigrationLockLost
     */
    public function beforeMigration(): void
    {
        if ($this->lock !== null && ! $this->lock->held()) {
            throw new MigrationLockLost;
        }
        $this->started = true;
    }

    /** Whether a migration has begun since the watching started. */
    public function started(): bool
    {
        return $this->started;
    }
}
