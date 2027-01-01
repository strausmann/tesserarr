<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bounds the two addresses of a request that end up in the session, also of a visitor without a sign-in: the address
 * itself (previous page, intended page) and the Referer header (the page to go back to). A longer request address is
 * answered with 414, a longer Referer is dropped (the access log keeps it).
 */
final class LimitRequestAddress
{
    public const MAX_URI = 8192;

    public const MAX_REFERER = 2048;

    public function handle(Request $request, Closure $next): Response
    {
        if (strlen($request->getRequestUri()) > self::MAX_URI) {
            // A browser that opens the address itself gets a sentence, everything else the code.
            if ($request->is('api/*') || $request->expectsJson() || $request->headers->has('X-Inertia')) {
                return response()->json(['error' => 'uri_too_long'], Response::HTTP_REQUEST_URI_TOO_LONG);
            }
            $text = __('request.address_too_long', [], $request->getPreferredLanguage(['en', 'de']) ?? 'en');

            return response((string) $text, Response::HTTP_REQUEST_URI_TOO_LONG, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $referer = $request->headers->get('Referer');
        if ($referer !== null && strlen($referer) > self::MAX_REFERER) {
            $request->attributes->set(OwnOriginReferer::ORIGINAL, $referer);
            $request->headers->remove('Referer');
        }

        return $next($request);
    }
}
