<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Backup;

use App\Audit\AuditEntry;
use App\Support\SelfTest\Heartbeat;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Whether Tesserarr was in use after a moment, as far as the database can tell:
 * the marks of the worker and the scheduler (kept for a day) and the audit log.
 * The entries of migrate and restore themselves do not count.
 *
 * A source that cannot be read (its table comes with a pending migration) says
 * nothing.
 */
final class LastUse
{
    public function __construct(private readonly Heartbeat $heartbeat) {}

    /** The latest sign of use after $since, or null when there is none. */
    public function after(CarbonImmutable $since): ?CarbonImmutable
    {
        $seen = [];
        try {
            foreach (['scheduler', Heartbeat::workerName((string) config('queue.default'))] as $name) {
                $seen[] = $this->heartbeat->lastAt($name);
            }
        } catch (Throwable) {
            // no cache table yet
        }
        try {
            $entry = AuditEntry::query()->where('action', 'not like', 'database.%')->latest('occurred_at')->first();
            $seen[] = $entry?->occurred_at->getTimestamp();
        } catch (Throwable) {
            // no audit table yet
        }
        $latest = max([0, ...array_filter($seen)]);

        return $latest > $since->getTimestamp() ? CarbonImmutable::createFromTimestampUTC($latest) : null;
    }
}
