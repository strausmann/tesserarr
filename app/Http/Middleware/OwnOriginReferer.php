<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "The page before" is a page of this instance or none. back(), url()->previous() and every redirect the framework
 * builds from them (a validation error, a busy lock) follow the Referer header, which names whatever site led here,
 * such as the mail server that sends a browser back after a sign-in. A header of another origin is taken out, so
 * those redirects fall back to the last own page of the session, the fallback of the call, or "/". The access log
 * keeps what was sent (ORIGINAL).
 */
final class OwnOriginReferer
{
    public const ORIGINAL = 'tesserarr.referer';

    public function handle(Request $request, Closure $next): Response
    {
        $referer = $request->headers->get('Referer');
        if ($referer !== null && ! self::isOwn($request, $referer)) {
            $request->attributes->set(self::ORIGINAL, $referer);
            $request->headers->remove('Referer');
        }

        return $next($request);
    }

    /**
     * An absolute address of the host and port the request came to, never one with a user part. A backslash, a space
     * or a control character is refused: a browser and parse_url() do not read them alike. https counts as own on a
     * request that looks like http (a proxy that is not named as trusted), never the other way round.
     */
    private static function isOwn(Request $request, string $referer): bool
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $referer) === 1) {
            return false;
        }
        $parts = parse_url($referer);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== 'https' && ($scheme !== 'http' || $request->isSecure())) {
            return false;
        }
        $port = $parts['port'] ?? null;
        $authority = ($parts['host'] ?? '').($port === null || $port === ($scheme === 'https' ? 443 : 80) ? '' : ':'.$port);

        return strcasecmp($authority, $request->getHttpHost()) === 0;
    }
}
