<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Header;

use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Mfa\MfaEvidence;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The door of the header sign-in (`GET /auth/header`, task 15). It decides
 * whether the request may speak for a portal, and only then reads who the
 * portal says the person is:
 *
 * 1. The method is switched on (`login.header.enabled`), else 404.
 * 2. A shared secret is set in the environment, else every request is refused.
 * 3. The DIRECT peer of the connection (`REMOTE_ADDR`) is one of
 *    TESSERARR_HEADER_AUTH_PROXIES. Not `$request->ip()`: behind TrustProxies
 *    that is the client address taken from X-Forwarded-For, which anybody can
 *    write.
 * 4. The secret header carries the shared secret (`hash_equals`, one value).
 * 5. Only now the subject header (and, optional, name and email) is read.
 *
 * Whatever fails answers the same way (refused(): back to the sign-in page,
 * one message); the reason is a fixed word in the log. The roles of the
 * portal are not read at all (Spec 9.4).
 */
final class HeaderAuthMiddleware
{
    /** The request attribute that carries the IdentityClaim to the controller. */
    public const CLAIM = 'header_auth.claim';

    private const SUBJECT_MAX = 255;

    public function __construct(private readonly LoginMethodSettings $methods) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->methods->enabled(LoginMethod::Header), 404);

        try {
            $request->attributes->set(self::CLAIM, $this->claimOf($request, $this->config()));
        } catch (HeaderSignInFailed $failed) {
            return HeaderLoginController::refused($request, $failed);
        }

        return $next($request);
    }

    private function config(): HeaderAuthConfig
    {
        return HeaderAuthConfig::fromConfig((array) config('tesserarr.header_auth'));
    }

    /** @throws HeaderSignInFailed */
    private function claimOf(Request $request, HeaderAuthConfig $config): IdentityClaim
    {
        $problem = $config->setupProblem();
        if ($problem !== null) {
            throw new HeaderSignInFailed($problem);
        }
        // The peer of the connection itself: never `ip()`, which follows X-Forwarded-For from a trusted proxy.
        $peer = $request->server('REMOTE_ADDR');
        if (! is_string($peer) || ! $config->isProxy($peer)) {
            throw new HeaderSignInFailed(HeaderSignInFailed::UNTRUSTED_PEER);
        }

        $secret = $request->headers->all(strtolower($config->secretHeader));
        if ($secret === [] || ! is_string($secret[0] ?? null) || trim($secret[0]) === '') {
            throw new HeaderSignInFailed(HeaderSignInFailed::MISSING_SECRET);
        }
        if (count($secret) !== 1 || ! $config->secretMatches(trim($secret[0]))) {
            throw new HeaderSignInFailed(HeaderSignInFailed::BAD_SECRET);
        }

        // From here on the request is the proxy's: the identity may be read.
        $subject = $request->headers->all(strtolower($config->subjectHeader));
        if ($subject === []) {
            throw new HeaderSignInFailed(HeaderSignInFailed::MISSING_SUBJECT);
        }
        $value = trim((string) ($subject[0] ?? ''));
        // FrankenPHP joins repeated header lines into one value with ", ": PHP then sees a single entry, so the
        // count only guards the SAPIs that keep them apart. No preset sends a comma in an id or a user name.
        if (count($subject) !== 1 || str_contains($value, ',') || $value === '' || strlen($value) > self::SUBJECT_MAX || ! mb_check_encoding($value, 'UTF-8') || preg_match('/\p{C}/u', $value) === 1) {
            throw new HeaderSignInFailed(HeaderSignInFailed::BAD_SUBJECT);
        }

        return new IdentityClaim(
            LoginMethod::Header,
            $config->providerKey(),
            $value,
            null,
            $this->optional($request, $config->emailHeader, HeaderSignIn::usableEmail(...)),
            $this->optional($request, $config->nameHeader, HeaderSignIn::usableName(...)),
            MfaEvidence::NotProven,
        );
    }

    /**
     * The value of an optional header, when it came once and is usable.
     *
     * @param  callable(string): ?string  $usable
     */
    private function optional(Request $request, ?string $header, callable $usable): ?string
    {
        if ($header === null) {
            return null;
        }
        $values = $request->headers->all(strtolower($header));

        return count($values) === 1 && is_string($values[0]) ? $usable($values[0]) : null;
    }
}
