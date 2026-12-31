<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The security headers of every answer of the application and the one place
 * that names what a page may load (ADR-0023).
 *
 * Three policies, chosen by what the answer is:
 *
 * - PAGE: an HTML page of the application. Scripts only from this origin, no
 *   inline script at all; the one inline element that exists (the font style
 *   of Vite's `@fonts`) carries the nonce of the request; a style attribute
 *   is refused. Nothing else is named: to let a page load from a new origin,
 *   add that origin to the directive below, with the reason, and to the pinned
 *   text in tests/Feature/Security/SecurityHeadersTest.php.
 * - REFERENCE: the API reference at /docs/api (Scalar). Its start script is
 *   inline and carries the nonce; Scalar writes style elements while it runs,
 *   so style-src allows inline there and only there. Scripts stay nonce-bound.
 * - DATA: everything else (JSON, files, the document of the reference): nothing
 *   may load, and the answer is never framed.
 *
 * The class has no state: the nonce is made per request by
 * App\Http\Middleware\AddSecurityHeaders and passed in (worker-safe code).
 */
final class SecurityHeaders
{
    /** Request attribute the nonce of the request is kept in (views read it with nonce()). */
    public const NONCE_ATTRIBUTE = 'csp_nonce';

    /** The route of the API reference: the only page with a policy of its own. */
    public const REFERENCE_ROUTE = 'api-reference';

    /** Placeholder for the nonce source in the tables below. */
    private const NONCE = '{nonce}';

    /** Placeholder for the address of the live connection (Reverb behind /app) in the tables below. */
    private const LIVE = '{live}';

    /**
     * The page policy, directive by directive. Every source has a reason:
     *
     * - script-src 'self': the bundle and its chunks (loaded with import()); no nonce, no inline script exists.
     * - style-src nonce: the font style of `@fonts` is inline; the stylesheets are files.
     * - img-src data: the QR code of the authenticator setup is a data address; the OIDC logos are served by us.
     * - connect-src {live}: the WebSocket of the live interface, on the host of the page (Safari did not count it under 'self').
     * - form-action 'self': every form posts to this instance; a redirect to a sign-in provider is a navigation
     *   the browser starts itself (Inertia::location), which form-action does not govern.
     */
    private const PAGE = [
        'default-src' => ["'none'"],
        'script-src' => ["'self'"],
        'style-src' => ["'self'", self::NONCE],
        'img-src' => ["'self'", 'data:'],
        'font-src' => ["'self'"],
        'connect-src' => ["'self'", self::LIVE],
        'object-src' => ["'none'"],
        'base-uri' => ["'none'"],
        'form-action' => ["'self'"],
        'frame-ancestors' => ["'none'"],
    ];

    /**
     * The policy of /docs/api. The relaxed part is style-src 'unsafe-inline' (Scalar creates style elements at run
     * time; a nonce cannot reach them and would switch 'unsafe-inline' off); scripts keep the nonce.
     */
    private const REFERENCE = [
        'default-src' => ["'none'"],
        'script-src' => ["'self'", self::NONCE],
        'style-src' => ["'self'", "'unsafe-inline'"],
        'img-src' => ["'self'", 'data:'],
        'font-src' => ["'self'", 'data:'],
        'connect-src' => ["'self'"],
        'object-src' => ["'none'"],
        'base-uri' => ["'none'"],
        'form-action' => ["'none'"],
        'frame-ancestors' => ["'none'"],
    ];

    /** The policy of everything that is not a page: it may load nothing, and nothing frames it. */
    public const DATA_POLICY = "default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'; sandbox";

    /**
     * What the interface asks of the browser. The ones it never asks for are off; passkeys (WebAuthn) and copying a
     * code or token to the clipboard stay allowed for this origin.
     */
    public const PERMISSIONS_POLICY = 'accelerometer=(), autoplay=(), camera=(), clipboard-write=(self), display-capture=(), geolocation=(), gyroscope=(), magnetometer=(), microphone=(), payment=(), publickey-credentials-create=(self), publickey-credentials-get=(self), usb=()';

    /**
     * A link of an invitation or of a recovery never leaves the origin: another site gets no Referer from a click
     * (the token travels in the fragment, which is never sent, but this holds even if one day it does not), and the
     * address of the instance does not reach scalar.com or a provider either.
     */
    public const REFERRER_POLICY = 'same-origin';

    /**
     * The headers an answer gets, by name. The middleware sets each one only where the answer has not set it itself
     * (the OIDC logo carries a stricter policy of its own).
     *
     * @return array<string, string>
     */
    public static function for(Request $request, Response $response, string $nonce): array
    {
        $headers = [
            'Content-Security-Policy' => self::policy($request, $response, $nonce),
            'X-Content-Type-Options' => 'nosniff',
            // Old browsers do not know frame-ancestors.
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => self::REFERRER_POLICY,
            'Permissions-Policy' => self::PERMISSIONS_POLICY,
            // No page of another origin loads an answer of this one (an image, a script, a no-cors fetch).
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];

        // A page that opened one of ours, from another origin, loses its handle on the window. Nothing here needs one:
        // each sign-in with a provider is a navigation of the whole window, and the windows the interface opens are
        // opened with noopener. A browser ignores the header on an origin it does not trust, and reports that as an
        // error on every page: so it is sent over https (as APP_URL says, or as the request shows) and on localhost.
        if (self::isPage($response) && self::isTrustworthy($request)) {
            $headers['Cross-Origin-Opener-Policy'] = 'same-origin';
        }

        // Only on a connection the application recognises as https: TLS ends at a proxy, and X-Forwarded-Proto counts
        // only from a proxy named in TESSERARR_TRUSTED_PROXIES (TrustProxies). A client cannot claim it.
        // Off unless the operator asks (null); 0 is sent as max-age=0, the withdrawal.
        $maxAge = config('tesserarr.hsts_max_age');
        if (is_int($maxAge) && $request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age='.$maxAge;
        }

        return $headers;
    }

    private static function isTrustworthy(Request $request): bool
    {
        return $request->isSecure()
            || str_starts_with((string) config('app.url'), 'https://')
            || in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /** The nonce of the request, for the views that print an inline element (an empty string outside a request). */
    public static function nonce(Request $request): string
    {
        $nonce = $request->attributes->get(self::NONCE_ATTRIBUTE);

        return is_string($nonce) ? $nonce : '';
    }

    /** Whether the answer is a page the browser renders: HTML, or not yet typed (Symfony adds text/html on send). */
    public static function isPage(Response $response): bool
    {
        if ($response instanceof BinaryFileResponse) {
            return false;
        }

        $type = $response->headers->get('Content-Type');

        return $type === null || str_starts_with(strtolower($type), 'text/html');
    }

    /**
     * The address a WebSocket to the host of the page has: ws or wss, the host and a port if the page has one. Null
     * for anything that is not a host name, an IPv4 address or an IPv6 literal, so nothing else gets into the header.
     */
    public static function liveSource(bool $secure, string $httpHost): ?string
    {
        if (preg_match('/^(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:.]+\])(?::\d{1,5})?$/', $httpHost) !== 1) {
            return null;
        }

        return ($secure ? 'wss://' : 'ws://').$httpHost;
    }

    /**
     * The origin of the Vite dev server (http and ws) while `npm run dev` runs in a local environment, else nothing.
     * A production instance never reads it: the hot file only exists next to a dev server.
     *
     * @return list<string>
     */
    private static function devSources(): array
    {
        if (! app()->environment('local') || ! Vite::isRunningHot()) {
            return [];
        }

        $parts = parse_url(trim((string) @file_get_contents(Vite::hotFile())));
        if (! is_array($parts) || ! isset($parts['host']) || preg_match('/^[A-Za-z0-9.\\-\\[\\]:]+$/', $parts['host']) !== 1) {
            return [];
        }
        $host = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return ['http://'.$host, 'ws://'.$host];
    }

    private static function policy(Request $request, Response $response, string $nonce): string
    {
        if (! self::isPage($response)) {
            return self::DATA_POLICY;
        }

        $live = self::liveSource($request->isSecure(), $request->getHttpHost());
        $table = $request->route()?->getName() === self::REFERENCE_ROUTE ? self::REFERENCE : self::PAGE;

        $dev = self::devSources();
        $directives = [];
        foreach ($table as $directive => $sources) {
            $words = [];
            // Local development only: the modules and the HMR socket come from the dev server of Vite.
            if ($dev !== [] && in_array($directive, ['script-src', 'style-src', 'font-src', 'img-src', 'connect-src'], true)) {
                $sources = [...$sources, ...$dev];
            }
            foreach ($sources as $source) {
                $word = match ($source) {
                    self::NONCE => "'nonce-".$nonce."'",
                    self::LIVE => $live,
                    default => $source,
                };
                if ($word !== null) {
                    $words[] = $word;
                }
            }
            $directives[] = $directive.' '.implode(' ', $words);
        }

        return implode('; ', $directives);
    }
}
