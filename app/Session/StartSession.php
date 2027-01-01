<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Session;

use App\Http\Throttle\AddressKey;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * The framework's StartSession, with the rules of ADR-0043 for what the browser holds afterwards:
 *
 * - It saves before it sets the cookies: the answer of a request whose session ended while it ran names no session.
 * - A request with the id of a session that just ended gets a new one under a new id, or, sent in the background
 *   (BackgroundRequest), a 409 before anything runs.
 * - A background request sends the cookies only when the id or the token changed, so a late answer cannot put an
 *   old one back. Once a lifetime it sends them anyway, and every cookie lives two lifetimes: a page that only
 *   reloads is signed out no sooner than its session ends on the server.
 *
 * And for what a visitor without a sign-in can make the server keep, since every request without a session cookie
 * starts a session of its own:
 *
 * - One address starts at most NEW_SESSIONS_PER_MINUTE of them (429 beyond). A browser that has its cookie does not
 *   count, so a household or a proxy behind one address is not slowed down.
 * - A visitor's page to go back to is kept without its query, and the page to open after the sign-in only up to
 *   PREVIOUS_URL_BYTES.
 */
final class StartSession extends FrameworkStartSession
{
    /** The longest address kept as the page to go back to. */
    private const PREVIOUS_URL_BYTES = 2048;

    public const NEW_SESSIONS_PER_MINUTE = 120;

    /** When this session's cookies were last sent, kept in the session. */
    private const COOKIES_SENT = '_cookies_sent';

    /**
     * @param  Session  $session
     * @return mixed
     */
    protected function handleStatefulRequest(Request $request, $session, Closure $next)
    {
        $this->countNewSession($request, $session);
        $request->setLaravelSession($this->startSession($request, $session));

        $merging = $session instanceof MergingStore || $session instanceof MergingEncryptedStore ? $session : null;
        $background = BackgroundRequest::is($request);
        if ($merging?->startedEnded()) {
            if ($background) {
                return BackgroundRequest::refuse($request);
            }
            $merging->startAfresh();
        }
        $token = $session->token();

        $this->collectGarbage($session);

        /** @var Response $response */
        $response = $next($request);

        $this->storeCurrentUrl($request, $session);
        $this->boundIntendedUrl($session);

        $sends = $merging === null || ! $background || $this->needsCookies($request, $session, $token);
        if ($merging !== null && $sends) {
            $this->noteCookies($session);
        }

        $this->saveSession($request);

        if ($merging === null) {
            $this->addCookieToResponse($response, $session);

            return $response;
        }

        $config = $this->manager->getSessionConfig();
        // A token of a session that is gone, or one another request replaced, would fail the next form.
        if (! $sends || $merging->hasEnded() || $merging->tokenReplaced()) {
            $response->headers->removeCookie('XSRF-TOKEN', $config['path'], $config['domain']);
        }
        if (! $sends || $merging->hasEnded()) {
            return $response;
        }

        $this->addCookieToResponse($response, $session);
        if (! $merging->tokenReplaced()) {
            // As the framework's CSRF middleware names it, which sets none on a refusal and for one lifetime only.
            $response->headers->setCookie(new Cookie('XSRF-TOKEN', (string) $session->token(), $this->getCookieExpirationDate(), $config['path'], $config['domain'], $config['secure'], false, false, $config['same_site'] ?? null, $config['partitioned'] ?? false));
        }

        return $response;
    }

    /**
     * @param  Session  $session
     */
    protected function storeCurrentUrl(Request $request, $session)
    {
        // A long address would be carried by every save and every merge of the session.
        if (strlen($request->fullUrl()) <= self::PREVIOUS_URL_BYTES) {
            parent::storeCurrentUrl($request, $session);
        }
        if ($request->user() === null && $session->previousUrl() === $request->fullUrl()) {
            $session->setPreviousUrl($request->url());
        }
    }

    protected function getCookieExpirationDate()
    {
        $expires = parent::getCookieExpirationDate();

        return $expires instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($expires)->modify('+'.$this->getSessionLifetimeInSeconds().' seconds')
            : $expires;
    }

    private function countNewSession(Request $request, Session $session): void
    {
        // A cookie this server did not write is gone by now (EncryptCookies).
        if ($request->cookies->get($session->getName()) !== null) {
            return;
        }
        $key = 'new-session:'.AddressKey::of((string) $request->ip());
        if (RateLimiter::tooManyAttempts($key, self::NEW_SESSIONS_PER_MINUTE)) {
            throw new TooManyRequestsHttpException(RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key);
    }

    private function boundIntendedUrl(Session $session): void
    {
        $intended = $session->get('url.intended');
        if (! is_string($intended) || strlen($intended) <= self::PREVIOUS_URL_BYTES) {
            return;
        }
        $path = explode('?', $intended, 2)[0];
        if (strlen($path) <= self::PREVIOUS_URL_BYTES) {
            $session->put('url.intended', $path);
        } else {
            $session->forget('url.intended');
        }
    }

    private function needsCookies(Request $request, Session $session, ?string $token): bool
    {
        return $session->getId() !== $request->cookies->get($session->getName())
            || $session->token() !== $token
            || now()->getTimestamp() - (int) $session->get(self::COOKIES_SENT, 0) > $this->getSessionLifetimeInSeconds();
    }

    private function noteCookies(Session $session): void
    {
        // Not on every request: a session that did not change is written back as it is.
        if (now()->getTimestamp() - (int) $session->get(self::COOKIES_SENT, 0) > 60) {
            $session->put(self::COOKIES_SENT, now()->getTimestamp());
        }
    }
}
