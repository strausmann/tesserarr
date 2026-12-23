<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Security\SecurityHeaders;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puts the security headers on every answer of the application (ADR-0023):
 * the Content Security Policy, nosniff, no framing, the Referrer-Policy, the
 * Permissions-Policy and, on a connection recognised as https, HSTS. What each
 * policy allows is in App\Http\Security\SecurityHeaders.
 *
 * Global and outermost (prepended), so a 404 without a route, a refused host,
 * an error page and a redirect carry them too. Files that Caddy serves never
 * reach PHP; docker/Caddyfile gives them nosniff and a default set.
 *
 * The nonce is made here, once per request, from the system's random source,
 * and kept on the request; Vite prints it into its tags. Vite keeps it in a
 * property of an object that lives as long as a worker, so it is written on
 * every request before anything renders and replaced by a throwaway value when
 * the request ends: no answer ever names a nonce an earlier one used.
 */
final class AddSecurityHeaders
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = base64_encode(random_bytes(18));
        $request->attributes->set(SecurityHeaders::NONCE_ATTRIBUTE, $nonce);
        Vite::useCspNonce($nonce);

        $response = $next($request);

        foreach (SecurityHeaders::for($request, $response, $nonce) as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        // A page names a nonce, so a copy must never be handed to somebody else: private, and revalidated.
        if (SecurityHeaders::isPage($response)) {
            $response->setPrivate();
            // `no-store` already forbids any copy; a page that set it keeps exactly what it set.
            if (! $response->headers->hasCacheControlDirective('no-store')) {
                $response->headers->addCacheControlDirective('no-cache');
            }
        }

        return $response;
    }

    /** After the answer is sent: Vite holds a value that no answer has used. */
    public function terminate(Request $request, Response $response): void
    {
        Vite::useCspNonce();
    }
}
