<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

/**
 * The folders an earlier scan reported, indexed for FolderScanner's incremental
 * mode (task 18a): a path to its mtime, its direct file bytes and the names of
 * its folders. The central instance builds it from the table, the satellite
 * from what it sent last time; the scanner only asks it (`__invoke`).
 */
final class KnownTree
{
    /** @var array<string, array{int, int, int, int}> path to [mtime, scannedAt, entryCount, recursive size] */
    private array $folders = [];

    /** @var array<string, list<string>> path of a folder to the names of its folders */
    private array $children = [];

    /** @var array<string, int> path to the recursive sizes of its folders, summed */
    private array $childSizes = [];

    /**
     * @param  iterable<FolderIndexEntry>  $entries
     * @param  int  $scannedAt  a moment at or before the entries were read
     */
    public static function fromEntries(iterable $entries, int $scannedAt): self
    {
        $tree = new self;
        foreach ($entries as $entry) {
            $tree->add($entry, $scannedAt);
        }

        return $tree;
    }

    public function add(FolderIndexEntry $entry, int $scannedAt): void
    {
        $this->folders[$entry->path] = [$entry->mtime, $scannedAt, $entry->entryCount, $entry->sizeBytes];
        $parent = $entry->parentPath();
        if ($parent !== null) {
            $this->children[$parent][] = $entry->name();
            $this->childSizes[$parent] = ($this->childSizes[$parent] ?? 0) + $entry->sizeBytes;
        }
    }

    public function count(): int
    {
        return count($this->folders);
    }

    /** The folder as an earlier scan saw it; null when it is unknown, or its numbers cannot be trusted. */
    public function __invoke(string $path): ?KnownFolder
    {
        if (! isset($this->folders[$path])) {
            return null;
        }
        [$mtime, $scannedAt, $entryCount, $size] = $this->folders[$path];

        $own = $size - ($this->childSizes[$path] ?? 0);
        $names = $this->children[$path] ?? [];
        if ($own < 0) {
            // The sizes do not add up (a scan was cut off): read the folder instead of guessing.
            return null;
        }
        sort($names, SORT_STRING);

        return new KnownFolder($mtime, $scannedAt, $entryCount, $own, $names);
    }
}
