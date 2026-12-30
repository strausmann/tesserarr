<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Backup;

use RuntimeException;

/**
 * A backup could not be read or restored. The message is safe for the console
 * and the log; the lines of pg_restore are filtered for the console only.
 */
final class RestoreFailed extends RuntimeException
{
    /** @param  list<string>  $lines */
    public function __construct(string $message, public readonly array $lines = [])
    {
        parent::__construct($message);
    }
}
