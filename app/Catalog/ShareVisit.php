<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * When an account last opened the list of shares (task 21a): the baseline of
 * "new since your last visit". One row per account and share, written by
 * FriendShareSummary::markVisited() after the figures of that very request
 * are made, so the request that shows "3 new" is the one that resets it.
 *
 * @property int $user_id
 * @property int $media_share_id
 * @property Carbon $last_visited_at
 */
final class ShareVisit extends Model
{
    protected $table = 'share_visits';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    /** @var array<string, string> */
    protected $casts = ['last_visited_at' => 'datetime'];
}
