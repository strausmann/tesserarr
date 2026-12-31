<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;

/**
 * Notices that APP_URL says https while requests for its host arrive as http: a reverse proxy that
 * TESSERARR_TRUSTED_PROXIES does not name (or one that sends no X-Forwarded-Proto), or a browser that reaches the
 * instance directly. The session cookie is Secure then whatever a request says, so a browser on plain http cannot
 * sign in.
 *
 * Only a request for the host of APP_URL counts: a health probe or another name says nothing about visitors. Kept
 * in the cache, written at most once per window; nothing about the request is stored.
 */
final class HttpsNotice
{
    /** Seconds the notice stays after the request that raised it. */
    public const WINDOW = 900;

    private const KEY = 'tesserarr.https-notice';

    public function __construct(private readonly Cache $cache) {}

    public function note(Request $request): void
    {
        $url = (string) config('app.url');
        $host = parse_url($url, PHP_URL_HOST);
        if ($request->isSecure() || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https'
            || ! is_string($host) || strcasecmp($request->getHost(), $host) !== 0) {
            return;
        }
        $this->cache->add(self::KEY, 1, self::WINDOW);
    }

    public function raised(): bool
    {
        return $this->cache->has(self::KEY);
    }
}
