<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares;

use App\Execution\PathOutsideShare;
use App\Execution\PathResolver;
use App\MediaShares\Plex\FolderState;

/**
 * The rules for the root folder of a central share, the same for the manual form and
 * the import from Plex (task 22b): the real path is compared, never the text; a system
 * folder or a folder of Tesserarr is refused; the optional TESSERARR_SHARE_ROOTS limits
 * where a share may live; and one real path is the root of one share only (an overlap is
 * allowed, it only confuses). The file system is asked here, never in the database lock:
 * the callers resolve first and compare the rest in the lock (`sameRootInDatabase`).
 *
 * A refusal never repeats the path, and never says what the file system answered.
 */
class MediaShareRootRules
{
    public function __construct(private readonly ForbiddenRoots $forbidden, private readonly AllowedRoots $allowed) {}

    /**
     * The real path of $root, or null when it cannot be read as a folder.
     */
    public function resolve(string $root): ?string
    {
        try {
            return PathResolver::resolveWithin($root, '');
        } catch (PathOutsideShare) {
            return null;
        }
    }

    /**
     * The rule a folder breaks on its own (no other share asked): the text and the real path
     * are both checked against the system folders, so a folder that cannot be read still
     * counts as forbidden when its text is.
     *
     * @return FolderState::ForbiddenRoot|FolderState::OutsideAllowedRoots|null
     */
    public function refusal(string $clean, ?string $real): ?FolderState
    {
        if ($this->forbidden->forbids($clean) || ($real !== null && $this->forbidden->forbids($real))) {
            return FolderState::ForbiddenRoot;
        }
        if ($real !== null && ! $this->allowed->permits($real)) {
            return FolderState::OutsideAllowedRoots;
        }

        return null;
    }

    /**
     * The central shares with the real path of their root, loaded once for a whole selection
     * (the real path costs a file system call each).
     *
     * @return list<array{share: MediaShare, real: string}>
     */
    public function index(): array
    {
        $index = [];
        foreach (MediaShare::query()->where('site_type', SiteType::Central->value)->orderBy('id')->get() as $share) {
            $stored = (string) $share->root_path;
            $real = realpath($stored);
            $index[] = ['share' => $share, 'real' => $real === false ? $stored : AbsolutePath::clean($real)];
        }

        return $index;
    }

    /**
     * How $real relates to the shares of $index: the share with the same real path, and the
     * first one that lies in or above it.
     *
     * @param  list<array{share: MediaShare, real: string}>  $index
     * @return array{same: MediaShare|null, overlapping: MediaShare|null}
     */
    public function relate(array $index, string $real): array
    {
        $same = null;
        $overlapping = null;
        foreach ($index as $entry) {
            if ($entry['real'] === $real) {
                $same ??= $entry['share'];
            } elseif (ForbiddenRoots::covers($entry['real'], $real) || ForbiddenRoots::covers($real, $entry['real'])) {
                $overlapping ??= $entry['share'];
            }
        }

        return ['same' => $same, 'overlapping' => $overlapping];
    }

    /**
     * The only comparison made inside the lock `media_shares.root`: is a central share (other
     * than $ignoring) stored with exactly this path? Roots are stored as real paths.
     */
    public static function sameRootInDatabase(string $real, ?int $ignoring = null): bool
    {
        return MediaShare::query()->where('site_type', SiteType::Central->value)->where('root_path', $real)
            ->when($ignoring !== null, fn ($query) => $query->whereKeyNot($ignoring))->exists();
    }
}
