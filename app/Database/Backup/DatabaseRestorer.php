<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Backup;

/**
 * Reads a backup back into an empty database.
 */
interface DatabaseRestorer
{
    /**
     * @throws RestoreFailed when the file is not a readable backup
     */
    public function verify(string $path): void;

    /**
     * @throws RestoreFailed when the backup could not be read into $database completely
     */
    public function restore(string $path, string $database): void;
}
