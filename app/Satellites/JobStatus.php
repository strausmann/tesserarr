<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

/** Where a job of a satellite stands. `done`, `failed` and `expired` are final. */
enum JobStatus: string
{
    case Queued = 'queued';
    case Claimed = 'claimed';
    case Done = 'done';
    case Failed = 'failed';
    case Expired = 'expired';

    public function isFinal(): bool
    {
        return in_array($this, [self::Done, self::Failed, self::Expired], true);
    }
}
