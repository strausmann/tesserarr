<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Deletes the expired rows of the database cache. The database store keeps an
 * expired row until the same key is read again, which for many keys is never:
 * what was meant to live for seconds (the folder names of an instance, the
 * record of a mail) would stay in the database and in every backup of it.
 * Runs every minute (routes/console.php). Other stores expire by themselves.
 */
final class ExpiredCacheRows
{
    /** How many rows of the cache and of its locks were deleted. */
    public function prune(): int
    {
        $store = (array) config('cache.stores.'.config('cache.default'));
        if (($store['driver'] ?? null) !== 'database') {
            return 0;
        }
        $now = now()->getTimestamp();
        // Only our own keys: the table may be shared (CACHE_PREFIX).
        $own = config('cache.prefix').'%';

        return DB::connection($store['connection'] ?? null)->table((string) ($store['table'] ?? 'cache'))
            ->where('key', 'like', $own)->where('expiration', '<=', $now)->delete()
            + DB::connection($store['lock_connection'] ?? $store['connection'] ?? null)->table((string) ($store['lock_table'] ?? 'cache_locks'))
                ->where('key', 'like', $own)->where('expiration', '<=', $now)->delete();
    }
}
