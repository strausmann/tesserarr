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
 * is not on a globally routable address (an IPv4 address written as ::ffff:a.b.c.d is judged as the IPv4 address).
 * A proxy sits next to the application (loopback, a container network, a private or shared address); a client on the
 * public internet can send the header too, and must not raise the notice. Whoever is on the private side of the
 * network can still send it by hand: that is why one request is no sign.
 *
 * Kept in the cache, never in the memory of the worker (a worker holds the object for its whole life, and the
 * cache is shared by all processes):
 * - a sign is written at most once in PAUSE seconds. Between two writes a request costs one cache read (the failed
 *   add of the pause) and creates no key, so a flood of such requests cannot grow anything;
 * - to raise the notice THRESHOLD signs have to be written within one fixed window of WINDOW seconds (so one request
 *   is not enough);
 * - once raised, every written sign renews the notice for another WINDOW seconds. Steady traffic keeps it standing
 *   all the time; it goes away WINDOW seconds after the last written sign, that is no later than WINDOW seconds and
 *   up to PAUSE seconds earlier than the last request. A request sent once cannot leave it standing for good;
 * - the keys carry a short hash of the configured list, so changing TESSERARR_TRUSTED_PROXIES starts from zero.
 *
 * Known limit: "not globally routable" is the inverse of the list PHP keeps, so a 6to4 address (2002::/16) with a public
 * IPv4 core counts as not global and can raise the notice. 6to4 is deprecated (RFC 7526) and no source of public
 * clients worth a special case.
 *
 * Nothing about the request is stored: no address, no header value, only counts and a mark.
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

        $peer = self::unmapped((string) $request->server->get('REMOTE_ADDR', ''));

        // FILTER_FLAG_GLOBAL_RANGE fails for loopback, private, link-local, carrier-grade NAT (shared address space)
        // and documentation ranges.
        return filter_var($peer, FILTER_VALIDATE_IP) !== false
            && filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false;
    }

    /** "::ffff:8.8.8.8" is the IPv4 address 8.8.8.8, whatever PHP's range filter says about the mapped form. */
    public static function unmapped(string $address): string
    {
        $packed = str_contains($address, ':') ? @inet_pton($address) : false;
        if ($packed !== false && strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return $address;
    }

    public function note(Request $request): void
    {
        if (! self::looksLikeUntrustedProxy($request)) {
            return;
        }
        // The pause is kept in the cache: an atomic add that fails while it lasts (one read in the database store, one
        // SET NX in Redis, and no write while the pause stands).
        if (! $this->cache->add($this->key('pause'), 1, self::PAUSE)) {
            return;
        }
        if ($this->raised()) {
            $this->cache->put($this->key('raised'), 1, self::WINDOW);

            return;
        }
        $this->cache->add($this->key('count'), 0, self::WINDOW);
        if ((int) $this->cache->increment($this->key('count')) >= self::THRESHOLD) {
            $this->cache->put($this->key('raised'), 1, self::WINDOW);
        }
    }

    public function raised(): bool
    {
        return $this->cache->has($this->key('raised'));
    }

    private function key(string $part): string
    {
        $list = implode(',', array_map('strval', (array) config('tesserarr.trusted_proxies')));

        return 'tesserarr.proxy-notice.'.substr(hash('sha256', $list), 0, 8).'.'.$part;
    }
}
