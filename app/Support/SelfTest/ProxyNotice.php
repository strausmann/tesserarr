<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;

/**
 * Notices a reverse proxy that TESSERARR_TRUSTED_PROXIES does not name (N1 of #190): with an empty list every client
 * behind the proxy has the proxy's address, and the limits that count per address (token path, satellite lock) treat
 * them as one.
 *
 * What counts as a sign: the request carries X-Forwarded-For, and the peer that sent it is not trusted, and the peer
 * is not on a globally routable address. A proxy sits next to the application (loopback, a container network, a
 * private or Tailscale address); a client on the public internet can send the header too, and must not raise the
 * notice. Whoever is on the private side of the network can still send it by hand: that is why one request is no
 * sign.
 *
 * Kept in the cache, never in the memory of the worker (a worker holds the object for its whole life, and the
 * cache is shared by all processes):
 * - one write in at most PAUSE seconds, so a flood of such requests costs a read per request and one write per pause
 *   and creates no new keys;
 * - a counter of the writes inside one window of WINDOW seconds; the notice needs THRESHOLD of them, so it takes
 *   traffic over minutes, not one request;
 * - the window expires by itself: the notice goes away WINDOW seconds after the last sign that opened it, and cannot
 *   stay for good because of a request somebody sent once;
 * - the key carries a short hash of the configured list, so changing TESSERARR_TRUSTED_PROXIES starts from zero.
 *
 * Nothing about the request is stored: no address, no header value, only a count.
 */
final class ProxyNotice
{
    /** At most one count in this many seconds. */
    public const PAUSE = 30;

    /** Seconds one count window lasts; the notice is gone this long after it was opened. */
    public const WINDOW = 900;

    /** Counts inside one window that raise the notice. */
    public const THRESHOLD = 3;

    public function __construct(private readonly Cache $cache) {}

    /** True when the request looks like it came through a proxy that is not trusted. */
    public static function looksLikeUntrustedProxy(Request $request): bool
    {
        if (! $request->headers->has('X-Forwarded-For') || $request->isFromTrustedProxy()) {
            return false;
        }

        $peer = (string) $request->server->get('REMOTE_ADDR', '');

        // FILTER_FLAG_GLOBAL_RANGE fails for loopback, private, link-local, carrier-grade NAT (shared address space) and documentation ranges.
        return filter_var($peer, FILTER_VALIDATE_IP) !== false
            && filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false;
    }

    public function note(Request $request): void
    {
        if (! self::looksLikeUntrustedProxy($request)) {
            return;
        }
        // The pause is kept in the cache: an atomic add that fails while it lasts.
        if (! $this->cache->add($this->key('pause'), 1, self::PAUSE)) {
            return;
        }
        $this->cache->add($this->key('count'), 0, self::WINDOW);
        $this->cache->increment($this->key('count'));
    }

    public function raised(): bool
    {
        return (int) $this->cache->get($this->key('count'), 0) >= self::THRESHOLD;
    }

    private function key(string $part): string
    {
        $list = implode(',', array_map('strval', (array) config('tesserarr.trusted_proxies')));

        return 'tesserarr.proxy-notice.'.substr(hash('sha256', $list), 0, 8).'.'.$part;
    }
}
