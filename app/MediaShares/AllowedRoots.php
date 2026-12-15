<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares;

/**
 * The optional list of folders a media share may live in (task 22b,
 * TESSERARR_SHARE_ROOTS: `/path,/path`). Empty means no restriction. When it is set, the
 * real path of every row of the import and of the manual form must be equal to or
 * below one of the entries. An entry that is not a clean absolute path is ignored; a
 * list with only such entries therefore permits nothing, which is the safe way round.
 */
final class AllowedRoots
{
    /** Is the list set at all? */
    public function configured(): bool
    {
        return trim((string) config('tesserarr.share_roots')) !== '';
    }

    /** @return list<string> the entries as clean paths, and as real paths where they exist */
    public function entries(): array
    {
        $entries = [];
        foreach (explode(',', (string) config('tesserarr.share_roots')) as $entry) {
            if (trim($entry) === '') {
                continue;
            }
            try {
                $clean = AbsolutePath::clean(trim($entry));
            } catch (InvalidMediaShare) {
                continue;
            }
            $entries[$clean] = true;
            $real = realpath($clean);
            if ($real !== false) {
                $entries[AbsolutePath::clean($real)] = true;
            }
        }

        return array_keys($entries);
    }

    /** May a share live at $realPath? True when nothing is configured. */
    public function permits(string $realPath): bool
    {
        if (! $this->configured()) {
            return true;
        }
        foreach ($this->entries() as $entry) {
            if (ForbiddenRoots::covers($entry, $realPath)) {
                return true;
            }
        }

        return false;
    }
}
