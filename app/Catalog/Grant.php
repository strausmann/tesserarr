<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use App\Indexing\FolderIndexEntry;
use App\Indexing\InvalidIndexEntry;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A grant rule (task 21): the folder `relative_path` of a media share and
 * everything below it is open to one account, or to everybody when `user_id`
 * is empty (the default grant). '' is the whole share. Only GrantGate reads
 * the rules to decide anything.
 *
 * The path must be clean (no '.', '..', empty part or slash at either end):
 * the same rule the index keeps, checked before every write.
 *
 * `orphaned_at` is set by a scan that finds the folder gone (IndexWriter): the
 * rule is kept but decides nothing, so that a new folder of the same name does
 * not inherit it and a short disappearance deletes nothing. An operator
 * reactivates it (the folder is known again) or deletes it.
 *
 * @property int $id
 * @property int $media_share_id
 * @property int|null $user_id
 * @property string $relative_path
 * @property int|null $created_by
 * @property Carbon|null $orphaned_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['media_share_id', 'user_id', 'relative_path', 'created_by'])]
final class Grant extends Model
{
    protected $table = 'grants';

    protected function casts(): array
    {
        return ['orphaned_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        self::saving(function (self $grant): void {
            FolderIndexEntry::assertCleanPath((string) $grant->getAttribute('relative_path'));
        });
    }

    /** @throws InvalidIndexEntry */
    public static function assertPath(string $path): void
    {
        FolderIndexEntry::assertCleanPath($path);
    }

    /** @return BelongsTo<MediaShare, $this> */
    public function share(): BelongsTo
    {
        return $this->belongsTo(MediaShare::class, 'media_share_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
