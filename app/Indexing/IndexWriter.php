<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

use App\Catalog\FolderSortKey;
use App\MediaShares\MediaShare;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;

/**
 * Writes what a scan reported into the index (task 18a). One call takes a
 * batch of entries of the scan of $scopePath ('' is the whole share); the last
 * batch says `final`.
 *
 * - Upsert: `INSERT … ON CONFLICT (media_share_id, path) DO UPDATE`. A folder
 *   seen again keeps its `first_seen_at`. Every folder of one scan carries the
 *   same `scanned_at`, the start of that scan ($runStart; without one, this
 *   call's own moment, for a scan written in a single call).
 * - Final: the folders of the scope that this scan did not report are gone,
 *   and are removed: those whose `scanned_at` is older than $runStart. A scan
 *   that stopped before its final batch removes nothing.
 * - Sizes above the scope: a scan of a subtree changes the recursive sizes of
 *   its ancestors. The scanner reports the scanned folder last, so the final
 *   batch holds it: its size now, minus its size before, is added to every
 *   ancestor. The counts of the ancestors are left alone; only a scan of
 *   the ancestor itself can change them.
 * - Every path must lie inside the scope; the parent, the name and the depth
 *   are derived from the path, never taken from the sender.
 */
final class IndexWriter
{
    /** Stored back to the database in one statement per this many rows. */
    private const ROWS_PER_STATEMENT = 500;

    public function __construct(private readonly ConnectionInterface $db, private readonly FolderSortKey $sortKeys) {}

    /**
     * @param  iterable<FolderIndexEntry>  $entries
     *
     * @throws InvalidIndexEntry when an entry or the scope is not a clean path, or an entry lies outside the scope
     */
    public function apply(MediaShare $share, iterable $entries, string $scopePath, bool $final, ?CarbonInterface $runStart = null): IndexDelta
    {
        FolderIndexEntry::assertCleanPath($scopePath);
        $stamp = ($runStart ?? now())->format('Y-m-d H:i:s.uP');
        $shareId = (int) $share->getKey();

        $rows = [];
        $paths = [];
        $scopeEntry = null;
        foreach ($entries as $entry) {
            // The satellite's entries were checked by fromArray; the central scanner's are checked here.
            FolderIndexEntry::assertCleanPath($entry->path);
            if (! self::inside($scopePath, $entry->path)) {
                throw new InvalidIndexEntry('An entry lies outside the scanned folder.');
            }
            if ($entry->path === $scopePath) {
                $scopeEntry = $entry;
            }
            // A path twice in one batch: the later one wins, as one statement cannot touch a row twice.
            $paths[$entry->path] = $entry;
        }

        foreach ($paths as $entry) {
            $rows[] = [
                'media_share_id' => $shareId,
                'path' => $entry->path,
                'parent_path' => $entry->parentPath(),
                'name' => $entry->name(),
                'sort_key' => $this->sortKeys->of($entry->name()),
                'depth' => $entry->depth(),
                'entry_count' => $entry->entryCount,
                'child_folder_count' => $entry->childFolderCount,
                'size_bytes' => $entry->sizeBytes,
                'mtime' => gmdate('Y-m-d H:i:sO', $entry->mtime),
                'first_seen_at' => $stamp,
                'scanned_at' => $stamp,
            ];
        }

        return $this->db->transaction(function () use ($rows, $shareId, $scopePath, $scopeEntry, $final, $stamp): IndexDelta {
            $before = null;
            if ($final && $scopeEntry !== null && $scopePath !== '') {
                $before = $this->db->table('folder_index')->where('media_share_id', $shareId)->where('path', $scopePath)->value('size_bytes');
            }

            foreach (array_chunk($rows, self::ROWS_PER_STATEMENT) as $chunk) {
                $this->db->table('folder_index')->upsert(
                    $chunk,
                    ['media_share_id', 'path'],
                    ['parent_path', 'name', 'sort_key', 'depth', 'entry_count', 'child_folder_count', 'size_bytes', 'mtime', 'scanned_at'],
                );
            }

            $removed = 0;
            if ($final) {
                $removed = $this->removeUnreported($shareId, $scopePath, $stamp);
                if ($removed > 0) {
                    $this->orphanRules($shareId);
                }
                if ($scopeEntry !== null && $before !== null) {
                    $this->addToAncestors($shareId, $scopePath, $scopeEntry->sizeBytes - (int) $before);
                }
            }

            return new IndexDelta(count($rows), $removed);
        });
    }

    /**
     * Whether the index of $share holds more folders than it takes. While a scan runs, what was renamed or removed
     * is still there beside what replaced it: twice the ceiling. The final batch has removed it, so then the ceiling
     * itself holds. Asked in the transaction of the batch, after it was written; that is rolled back when the answer
     * is yes.
     *
     * $bound carries what a run knows from batch to batch: no more folders than this are stored. Each batch adds its
     * $added entries, and the table is counted only when the bound no longer shows that the share is below the
     * ceiling. Null counts.
     *
     * @param-out int $bound
     */
    public function pastCeiling(MediaShare $share, bool $final, int $added, ?int &$bound): bool
    {
        $ceiling = IndexRunner::maxEntries() * ($final ? 1 : 2);
        if ($bound !== null && $bound + $added <= $ceiling) {
            $bound += $added;

            return false;
        }
        $bound = $this->db->table('folder_index')->where('media_share_id', $share->getKey())->count();

        return $bound > $ceiling;
    }

    /**
     * The rules of folders that are no longer in the index stop deciding (security review L4): they are marked, not
     * deleted. A new folder of the same name must not inherit them, and a folder that is only gone for one scan must
     * not cost the rules. The whole-share rule ('') belongs to no folder.
     */
    private function orphanRules(int $shareId): void
    {
        $this->db->table('grants')
            ->where('media_share_id', $shareId)
            ->where('relative_path', '<>', '')
            ->whereNull('orphaned_at')
            ->whereNotExists(fn ($index) => $index->selectRaw('1')->from('folder_index')
                ->whereColumn('folder_index.media_share_id', 'grants.media_share_id')
                ->whereColumn('folder_index.path', 'grants.relative_path'))
            ->update(['orphaned_at' => now()]);
    }

    /** Whether $path is the scope or below it. */
    private static function inside(string $scopePath, string $path): bool
    {
        return $scopePath === '' || $path === $scopePath || str_starts_with($path, $scopePath.'/');
    }

    private function removeUnreported(int $shareId, string $scopePath, string $stamp): int
    {
        $query = $this->db->table('folder_index')
            ->where('media_share_id', $shareId)
            ->where('scanned_at', '<', $stamp);

        if ($scopePath !== '') {
            $query->where(function ($inScope) use ($scopePath): void {
                $inScope->where('path', $scopePath)
                    ->orWhereRaw("path like ? escape '\\'", [addcslashes($scopePath, '\\%_').'/%']);
            });
        }

        return $query->delete();
    }

    private function addToAncestors(int $shareId, string $scopePath, int $delta): void
    {
        if ($delta === 0) {
            return;
        }

        $ancestors = [''];
        $segments = explode('/', $scopePath);
        array_pop($segments);
        $path = '';
        foreach ($segments as $segment) {
            $path = $path === '' ? $segment : $path.'/'.$segment;
            $ancestors[] = $path;
        }

        $marks = implode(', ', array_fill(0, count($ancestors), '?'));
        $this->db->update(
            "update folder_index set size_bytes = greatest(size_bytes + ?, 0) where media_share_id = ? and path in ({$marks})",
            [$delta, $shareId, ...$ancestors],
        );
    }
}
