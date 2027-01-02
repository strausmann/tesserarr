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
    /** @var array<string, array{int, int, int, int, int}> path to [mtime, scannedAt, entryCount, recursive size, sizesAt] */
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

    public function add(FolderIndexEntry $entry, int $scannedAt, ?int $sizesAt = null): void
    {
        // sizesAt: the scan the size belongs to. A folder's own bytes are its size minus its folders' sizes,
        // which holds only when both are of the same scan.
        $this->folders[$entry->path] = [$entry->mtime, $scannedAt, $entry->entryCount, $entry->sizeBytes, $sizesAt ?? $scannedAt];
        $parent = $entry->parentPath();
        if ($parent !== null) {
            $this->children[$parent][] = $entry->name();
            $this->childSizes[$parent] = ($this->childSizes[$parent] ?? 0) + $entry->sizeBytes;
        }
    }

    /**
     * Puts what a scan of one subtree found in place of what was known of it,
     * and moves the sizes of the folders above by the difference, so the
     * numbers still add up. Without an earlier picture of the subtree there is
     * nothing to correct: false, and the caller drops the whole tree instead.
     *
     * @param  iterable<FolderIndexEntry>  $entries  the scan's entries, the scanned folder last
     * @return bool whether the subtree was replaced
     */
    public function replaceSubtree(string $scope, iterable $entries, int $scannedAt): bool
    {
        if ($scope === '' || ! isset($this->folders[$scope])) {
            return false;
        }

        $oldSize = $this->folders[$scope][3];
        $prefix = $scope.'/';
        // PHP turns a key such as '2026' into an integer.
        foreach (array_map('strval', array_keys($this->folders)) as $path) {
            if ($path === $scope || str_starts_with($path, $prefix)) {
                unset($this->folders[$path], $this->children[$path], $this->childSizes[$path]);
            }
        }

        $entry = new FolderIndexEntry($scope, 0, 0, 0, 0);
        $parent = (string) $entry->parentPath();
        $this->childSizes[$parent] = ($this->childSizes[$parent] ?? 0) - $oldSize;
        $this->children[$parent] = array_values(array_filter($this->children[$parent] ?? [], fn (string $name) => $name !== $entry->name()));

        // The new sizes join the scan of the folders around them, as they are reckoned into the sizes above: the
        // folders beside the subtree stay trusted. Only the moment the subtree was read is the new one.
        $sizesAt = $this->folders[$parent][4] ?? $scannedAt;
        $newSize = $oldSize;
        foreach ($entries as $found) {
            $this->add($found, $scannedAt, $sizesAt);
            if ($found->path === $scope) {
                $newSize = $found->sizeBytes;
            }
        }

        $delta = $newSize - $oldSize;
        $ancestor = $parent;
        while (true) {
            if (isset($this->folders[$ancestor])) {
                $this->folders[$ancestor][3] += $delta;
            }
            // The direct parent's child sizes were just moved by remove and add; the ones above hold the parent's size.
            if ($ancestor !== $parent) {
                $this->childSizes[$ancestor] = ($this->childSizes[$ancestor] ?? 0) + $delta;
            }
            if ($ancestor === '') {
                break;
            }
            $slash = strrpos($ancestor, '/');
            $ancestor = $slash === false ? '' : substr($ancestor, 0, $slash);
        }

        return true;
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
        [$mtime, $scannedAt, $entryCount, $size, $sizesAt] = $this->folders[$path];

        $own = $size - ($this->childSizes[$path] ?? 0);
        $names = $this->children[$path] ?? [];
        if ($own < 0) {
            // The sizes do not add up (a scan was cut off): read the folder instead of guessing.
            return null;
        }
        // A folder of another scan than its parent, later or earlier: a scan that stopped between the two left mixed
        // generations, and a subtraction of the two can come out non-negative and still wrong. Read the folder instead.
        // A complete scan stamps every folder it reports with its start, so this costs nothing after one.
        $prefix = $path === '' ? '' : $path.'/';
        foreach ($names as $name) {
            if (($this->folders[$prefix.$name][4] ?? 0) !== $sizesAt) {
                return null;
            }
        }
        sort($names, SORT_STRING);

        return new KnownFolder($mtime, $scannedAt, $entryCount, $own, $names);
    }
}
