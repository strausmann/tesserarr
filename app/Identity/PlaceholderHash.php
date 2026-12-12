<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The hash a failed sign-in checks the password against when no account
 * matches (task 11): the work is the same as for a wrong password, so the
 * answer time does not tell which names exist.
 *
 * It is made with the current bcrypt cost, never a constant: the cost is
 * part of the hash, and a placeholder of another cost would cause exactly
 * the time difference it is there to hide. Kept in the cache; made again
 * when the configured cost changed (Hasher::needsRehash). The web role
 * warms it at start (tesserarr:start), so the first failed sign-in after a
 * start does not pay for making it. The hasher is read on each call (the
 * Hash facade), so a changed cost is seen without a restart of the worker.
 */
final class PlaceholderHash
{
    public const CACHE_KEY = 'tesserarr.sign-in.placeholder-hash';

    /**
     * The default minimum time of a failed sign-in (config auth.timebox_duration),
     * in milliseconds: about twice one hash at cost 12 on a small server.
     */
    public const TIMEBOX_DEFAULT_MS = 750;

    public function __construct(private readonly Cache $cache) {}

    public function value(): string
    {
        $hash = $this->cache->get(self::CACHE_KEY);
        if (is_string($hash) && $hash !== '' && ! Hash::needsRehash($hash)) {
            return $hash;
        }

        $hash = Hash::make(Str::random(40));
        $this->cache->forever(self::CACHE_KEY, $hash);

        return $hash;
    }
}
