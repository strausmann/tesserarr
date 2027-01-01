<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Session;

use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;
use Symfony\Component\HttpFoundation\Response;

/**
 * The framework's StartSession, saving before it sets the cookie: the answer of a request whose session ended while
 * it ran names no session (ADR-0043). A browser that has a newer cookie by then keeps it.
 */
final class StartSession extends FrameworkStartSession
{
    /**
     * @param  Session  $session
     * @return mixed
     */
    protected function handleStatefulRequest(Request $request, $session, Closure $next)
    {
        $request->setLaravelSession($this->startSession($request, $session));

        $this->collectGarbage($session);

        /** @var Response $response */
        $response = $next($request);

        $this->storeCurrentUrl($request, $session);

        $this->saveSession($request);

        $merging = $session instanceof MergingStore || $session instanceof MergingEncryptedStore ? $session : null;
        if ($merging?->hasEnded() || $merging?->tokenReplaced()) {
            // The token of a session that is gone, or one another request replaced, would fail the next form.
            $config = $this->manager->getSessionConfig();
            $response->headers->removeCookie('XSRF-TOKEN', $config['path'], $config['domain']);
        }
        if ($merging?->hasEnded()) {
            return $response;
        }

        $this->addCookieToResponse($response, $session);

        return $response;
    }
}
