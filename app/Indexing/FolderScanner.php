<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

use App\Execution\PathOutsideShare;
use App\Execution\PathResolver;
use Closure;
use Generator;

/**
 * Walks the folders of one media share and reports each one (task 18a, N11).
 * The central instance (share on this server) and the satellite (share behind
 * it) run this very class, so both read the same way.
 *
 * What it reads and what it leaves alone:
 * - Only folders become entries. Files go into `entryCount` and `sizeBytes`
 *   (the sum of the sizes of the regular files below a folder, recursively),
 *   and nothing else of them is kept: no names, no contents.
 * - Symlinks are never followed. A link counts as a direct entry of its
 *   folder and adds no size; it is neither a folder nor a file here.
 * - Every folder is reached through PathResolver, and what it returns is what
 *   gets read, never the root and the path joined again (the TOCTOU rule of
 *   PathResolver). A folder that vanished, or that now leads out of the root,
 *   is left out.
 * - A folder that is swapped for another while it is listed (device and inode
 *   differ after the listing) is left out like one that vanished.
 * - A scope that leads through a symlink inside the share is refused: the
 *   folder would be indexed under two spellings.
 * - A folder whose name cannot be indexed (not UTF-8, longer than 255 bytes,
 *   control characters) or that lies deeper than FolderIndexEntry::MAX_DEPTH is
 *   left out and counted in skippedFolders(); it still counts as a direct
 *   entry of its parent.
 *
 * Incremental mode (Nachprüfung P6): the mtime of a folder changes when a
 * DIRECT entry is added, removed or renamed, never when something deeper
 * changes. So a known folder is checked with one stat, read only when its
 * mtime changed, and the walk goes on below it either way: a new folder two
 * levels down is found although the top folder looks unchanged. For a folder
 * that is not read, the counts come from the known state and its size is its
 * known direct file bytes plus the new sizes of its folders, so a change below
 * reaches every ancestor. A size change inside an unchanged folder (a file
 * overwritten in place) is invisible here and waits for the next full scan.
 *
 * Racy timestamps: a folder changed in the same second as it was read keeps
 * the mtime that was read. A known mtime is therefore trusted only when it is
 * RACY_WINDOW_SECONDS older than the read.
 *
 * Entries come children first, the scanned folder last; keys repeat, so use
 * foreach. The counters (readdirCalls(), statCalls()) belong to the instance:
 * make one per scan.
 */
final class FolderScanner
{
    public const RACY_WINDOW_SECONDS = 2;

    private int $readdirCalls = 0;

    private int $statCalls = 0;

    private int $skippedFolders = 0;

    private int $read = 0;

    /**
     * @param  int  $tickEvery  call $tick after this many directory entries were read
     * @param  (Closure(): void)|null  $tick  a sign of life while a long listing goes on
     */
    public function __construct(private readonly int $tickEvery = 1000, private readonly ?Closure $tick = null) {}

    /**
     * @param  string  $rootPath  absolute path of the share root
     * @param  string  $relativePath  the folder to scan below the root; '' is the root
     * @param  (callable(string): ?KnownFolder)|null  $known  what an earlier scan knew, used in incremental mode
     * @return Generator<int, FolderIndexEntry>
     *
     * @throws PathOutsideShare when the root is unusable or the folder is outside or missing
     */
    public function scan(string $rootPath, string $relativePath, ScanMode $mode, ?callable $known = null): Generator
    {
        FolderIndexEntry::assertCleanPath($relativePath);
        // The scanned folder itself is not skipped quietly: its refusal is the caller's answer.
        // The root is resolved once for the whole scan; every folder below is still resolved and checked against it.
        $root = PathResolver::resolveRoot($rootPath);
        $resolved = PathResolver::resolveBelow($root, $relativePath);
        // A scope that leads through a link inside the share resolves to another spelling than it was given in:
        // the folder would be indexed under both names. The path is clean here, so the plain join is the spelling.
        if (! self::spelledAs($root, $relativePath, $resolved)) {
            throw PathOutsideShare::because(PathOutsideShare::SYMLINK);
        }

        $entry = yield from $this->walk($root, $relativePath, $mode, $known);
        if ($entry === null) {
            throw PathOutsideShare::because(PathOutsideShare::MISSING);
        }

        yield $entry;
    }

    /** How many folders were listed (readdir) so far. */
    public function readdirCalls(): int
    {
        return $this->readdirCalls;
    }

    /** How many folders were checked with a stat so far. */
    public function statCalls(): int
    {
        return $this->statCalls;
    }

    /** How many folders were left out for their name or depth. */
    public function skippedFolders(): int
    {
        return $this->skippedFolders;
    }

    /**
     * Yields the entries below $relative and returns the entry of $relative
     * itself, or null when it is gone.
     *
     * @param  (callable(string): ?KnownFolder)|null  $known
     * @return Generator<int, FolderIndexEntry, mixed, FolderIndexEntry|null>
     */
    private function walk(string $root, string $relative, ScanMode $mode, ?callable $known): Generator
    {
        try {
            $absolute = PathResolver::resolveBelow($root, $relative);
        } catch (PathOutsideShare) {
            return null;
        }
        // The same rule as for the scanned folder: a folder that has become a link since it was listed would be
        // indexed under two spellings.
        if (! self::spelledAs($root, $relative, $absolute)) {
            return null;
        }

        // The stat cache would hand a second scan in the same process the mtime of the first.
        clearstatcache(true, $absolute);
        $stat = @stat($absolute);
        $this->statCalls++;
        if ($stat === false || ($stat['mode'] & 0o170000) !== 0o040000) {
            return null;
        }
        $mtime = (int) $stat['mtime'];

        $earlier = $mode === ScanMode::Incremental && $known !== null ? $known($relative) : null;
        if ($earlier !== null && $earlier->mtime === $mtime && $earlier->mtime <= $earlier->scannedAt - self::RACY_WINDOW_SECONDS) {
            return yield from $this->unchanged($root, $relative, $mode, $known, $earlier);
        }

        return yield from $this->listed($root, $relative, $absolute, $stat, $mode, $known);
    }

    /**
     * A folder whose mtime did not change: no readdir; its folders are still visited.
     *
     * @param  (callable(string): ?KnownFolder)|null  $known
     * @return Generator<int, FolderIndexEntry, mixed, FolderIndexEntry>
     */
    private function unchanged(string $root, string $relative, ScanMode $mode, ?callable $known, KnownFolder $earlier): Generator
    {
        $size = $earlier->ownFileBytes;
        $folders = 0;
        foreach ($earlier->childNames as $name) {
            $child = yield from $this->walk($root, self::join($relative, $name), $mode, $known);
            if ($child === null) {
                continue;
            }
            yield $child;
            $folders++;
            $size += $child->sizeBytes;
        }

        // A folder that vanished without touching this one's mtime is still an entry of it; only the count of folders drops.
        return new FolderIndexEntry($relative, $earlier->entryCount, $folders, $size, $earlier->mtime);
    }

    /**
     * A new folder, a changed one, or any in a full scan: read it.
     *
     * @param  array<int|string, int>  $stat  what stat() said about the folder before it was listed
     * @param  (callable(string): ?KnownFolder)|null  $known
     * @return Generator<int, FolderIndexEntry, mixed, FolderIndexEntry|null>
     */
    private function listed(string $root, string $relative, string $absolute, array $stat, ScanMode $mode, ?callable $known): Generator
    {
        $mtime = (int) $stat['mtime'];
        $handle = @opendir($absolute);
        $this->readdirCalls++;
        if ($handle === false) {
            return null;
        }

        $entries = 0;
        $size = 0;
        $folderNames = [];
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $found = @lstat($absolute.'/'.$name);
            if ($found === false) {
                continue; // gone since it was listed
            }
            $entries++;
            if ($this->tick !== null && ++$this->read % $this->tickEvery === 0) {
                ($this->tick)();
            }
            $type = $found['mode'] & 0o170000;
            if ($type === 0o100000) {
                $size += (int) $found['size'];
            } elseif ($type === 0o040000) {
                if (FolderIndexEntry::isIndexableName($name) && FolderIndexEntry::depthOf(self::join($relative, $name)) <= FolderIndexEntry::MAX_DEPTH && strlen(self::join($relative, $name)) <= FolderIndexEntry::MAX_PATH_BYTES) {
                    $folderNames[] = $name;
                } else {
                    $this->skippedFolders++;
                }
            }
        }
        closedir($handle);

        // TOCTOU: the path may lead to another folder than the one that was listed (swapped while it was read).
        // Counts and sizes of a folder of someone else must not become this one's; leave it out like a vanished one.
        clearstatcache(true, $absolute);
        $after = @stat($absolute);
        if ($after === false || $after['dev'] !== $stat['dev'] || $after['ino'] !== $stat['ino']) {
            return null;
        }
        sort($folderNames, SORT_STRING);

        $folders = 0;
        foreach ($folderNames as $name) {
            $child = yield from $this->walk($root, self::join($relative, $name), $mode, $known);
            if ($child === null) {
                continue;
            }
            yield $child;
            $folders++;
            $size += $child->sizeBytes;
        }

        return new FolderIndexEntry($relative, $entries, $folders, $size, $mtime);
    }

    /** Whether $resolved is the plain join of the resolved root and the clean relative path. */
    private static function spelledAs(string $root, string $relative, string $resolved): bool
    {
        return $relative === '' || $resolved === rtrim($root, '/').'/'.$relative;
    }

    private static function join(string $relative, string $name): string
    {
        return $relative === '' ? $name : $relative.'/'.$name;
    }
}
