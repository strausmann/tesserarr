<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

/**
 * What an earlier scan found out about one folder: the answer of a
 * `callable(string): ?KnownFolder` to FolderScanner (task 18a).
 *
 * `scannedAt` is a moment at or before the one the folder was read. The
 * scanner trusts an unchanged mtime only when it was at least
 * FolderScanner::RACY_WINDOW_SECONDS older than that: a change in the same
 * second as the read would otherwise keep the old mtime and be missed.
 */
final readonly class KnownFolder
{
    /**
     * @param  list<string>  $childNames  names of the folders directly below it, sorted
     * @param  int  $ownFileBytes  the sizes of its direct files: its recursive size minus its folders'
     */
    public function __construct(
        public int $mtime,
        public int $scannedAt,
        public int $entryCount,
        public int $ownFileBytes,
        public array $childNames,
    ) {}
}
