<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares\Plex;

/**
 * What the import knows about one folder row (task 22b). Only `readable` and
 * `overlaps_share` can be created, and only with a name that is `ok`.
 */
enum FolderState: string
{
    /** The folder can be read and nothing else is in the way. */
    case Readable = 'readable';
    /** Tesserarr cannot read it; the answer never says what the file system said. */
    case Unreadable = 'unreadable';
    /** The location is not a clean absolute path (the path of a Windows server, say). */
    case Invalid = 'invalid';
    /** No stored pair matches and the path of Plex is no folder here either. */
    case Unmapped = 'unmapped';
    /** The real path is the root of a share that exists. */
    case AlreadyShare = 'already_share';
    /** Lies in or above the root of a share that exists: a warning, still allowed. */
    case OverlapsShare = 'overlaps_share';
    /** Two rows of the selection point at the same real path. */
    case DuplicateInRequest = 'duplicate_in_request';
    /** Equal to, below or above a system folder or a folder of Tesserarr itself. */
    case ForbiddenRoot = 'forbidden_root';
    /** Outside TESSERARR_SHARE_ROOTS. */
    case OutsideAllowedRoots = 'outside_allowed_roots';

    public function creatable(): bool
    {
        return $this === self::Readable || $this === self::OverlapsShare;
    }
}
