<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares\Plex;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One remembered pair of the import from Plex (task 22b): a folder as a Plex connection names it and as
 * Tesserarr sees it. Not a path mapping of a share.
 *
 * @property int $id
 * @property int $connection_id
 * @property string $plex_prefix
 * @property string $local_prefix
 * @property int|null $created_by
 * @property Carbon|null $created_at
 */
#[Fillable(['connection_id', 'plex_prefix', 'local_prefix', 'created_by'])]
final class PlexImportPrefix extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'plex_import_prefixes';
}
