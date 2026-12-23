<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Audit;

use Carbon\CarbonImmutable;

/**
 * What one run of AuditPruner did. With a refusal, nothing was deleted and days and before are null.
 */
final readonly class PruneResult
{
    public function __construct(
        /** Entries deleted; in a dry run, entries that would be. */
        public int $deleted,
        public ?int $days,
        public ?CarbonImmutable $before,
        public int $batches = 0,
        /** false when the cap of blocks stopped the run and older entries are left for the next one. */
        public bool $complete = true,
        public bool $dryRun = false,
        public ?PruneRefusal $refusal = null,
    ) {}

    public static function refused(PruneRefusal $why): self
    {
        return new self(0, null, null, refusal: $why);
    }
}
