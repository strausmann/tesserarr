<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

/**
 * How much of a folder tree a scan reads (task 18a, N11).
 *
 * - Incremental: every known folder is checked with one stat; a folder is read
 *   (readdir) only when its mtime changed, or when it is new. The mtime of a
 *   folder changes when a DIRECT entry is added, removed or renamed, not when
 *   something deeper changes and not when a file is overwritten in place, so a
 *   change of a file size inside an unchanged folder waits for the next full
 *   scan: sizes are up to 7 days old.
 * - Full: every folder is read.
 *
 * The value is the name on the wire (the `mode` of an index_scan job).
 */
enum ScanMode: string
{
    case Incremental = 'incremental';
    case Full = 'full';
}
