<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a request that comes recognisably from another site and carries no session cookie, before a session
 * starts, so the answer sets no session and no XSRF cookie.
 *
 * A browser leaves a SameSite=Lax cookie out of another site's form or fetch, but stores what the answer of a
 * top-level form sets: a fresh anonymous session would replace the reader's own, which signs them out and drops
 * an invitation they hold. Such a request could not pass the CSRF check anyway.
 *
 * A link from another site (a GET or HEAD navigation: mail, chat, the return from a sign-in provider) carries
 * the cookie if there is one, and starts a session if there is none.
 */
final class RefuseForeignRequestWithoutSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->cookies->has((string) config('session.cookie')) && $this->foreign($request)) {
            abort(419);
        }

        return $next($request);
    }

    private function foreign(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            // Without fetch metadata a navigation cannot be told from anything else: it goes on.
            return $site === 'cross-site' && ($request->headers->get('Sec-Fetch-Mode') ?? 'navigate') !== 'navigate';
        }
        if ($site !== null) {
            return $site === 'cross-site';
        }

        // No fetch metadata (an old browser, or plain http): the browser still names the origin of a write.
        $origin = $request->headers->get('Origin');

        return $origin !== null && ! in_array($origin, [$request->getSchemeAndHttpHost(), $this->ownOrigin()], true);
    }

    private function ownOrigin(): string
    {
        $url = parse_url((string) config('app.url'));
        $port = isset($url['port']) ? ':'.$url['port'] : '';

        return ($url['scheme'] ?? 'http').'://'.($url['host'] ?? '').$port;
    }
}
