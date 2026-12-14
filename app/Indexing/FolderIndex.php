<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One folder of a media share's index (task 18a). Written only by IndexWriter;
 * read by the search and the level browser (task 21) through the two queries
 * below, which are the ones the indexes of the table are made for.
 *
 * @property int $media_share_id
 * @property string $path
 * @property string|null $parent_path
 * @property string $name
 * @property string $sort_key the key a level is sorted by (App\Catalog\FolderSortKey)
 * @property int $depth
 * @property int $entry_count
 * @property int $child_folder_count
 * @property int $size_bytes
 * @property Carbon $mtime
 * @property Carbon $first_seen_at
 * @property Carbon $scanned_at
 */
final class FolderIndex extends Model
{
    /** The shortest fragment a search takes: the trigram index works on three characters. */
    public const MIN_SEARCH_FRAGMENT = 3;

    protected $table = 'folder_index';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    /** @var array<string, string> */
    protected $casts = [
        'mtime' => 'datetime',
        'first_seen_at' => 'datetime',
        'scanned_at' => 'datetime',
    ];

    /**
     * One page of the folders directly below $parentPath ('' for the top
     * level), by name. A keyset page: pass the last name of the page before as
     * $afterName. Uses the index on (share, parent, name).
     *
     * @return Builder<self>
     */
    public static function childrenPage(int $shareId, string $parentPath, ?string $afterName = null, int $limit = 100): Builder
    {
        return self::query()
            ->where('media_share_id', $shareId)
            ->where('parent_path', $parentPath)
            ->when($afterName !== null, fn (Builder $query) => $query->where('name', '>', $afterName))
            ->orderBy('name')
            ->limit($limit);
    }

    /**
     * The folders whose name holds $fragment, without regard to case. Uses the
     * trigram index; a fragment under MIN_SEARCH_FRAGMENT characters is refused
     * (it would match nearly everything and the index cannot serve it).
     *
     * @return Builder<self>
     *
     * @throws FragmentTooShort
     */
    public static function nameContains(int $shareId, string $fragment): Builder
    {
        $fragment = trim($fragment);
        if (mb_strlen($fragment) < self::MIN_SEARCH_FRAGMENT) {
            throw new FragmentTooShort;
        }

        // LIKE wildcards in the fragment are literal characters here.
        $pattern = '%'.addcslashes($fragment, '\\%_').'%';

        return self::query()
            ->where('media_share_id', $shareId)
            ->where('name', 'ilike', $pattern)
            ->orderBy('path');
    }
}
