<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Session;

use App\Http\Middleware\SetLocale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the interface sends by itself or from a page that stays open, told apart in this one place (ADR-0043): a
 * partial reload of Inertia, and a request for JSON without Inertia (the session API, broadcasting/auth). A page
 * load, a visit or form of Inertia and the submission of a sign-in are not: they are what a person starts from, and
 * get a session.
 */
final class BackgroundRequest
{
    /** On the answer refuse() gives; lib/replaced-session.ts reads it. */
    public const HEADER = 'X-Tesserarr-Session';

    public const ERROR = 'session_replaced';

    /** Sign-ins that go over JSON (the passkey client). */
    private const SIGN_IN = ['login.store', 'two-factor.login.store', 'passkey.login-options', 'passkey.login', 'invite.passkey-options', 'invite.passkey'];

    public static function is(Request $request): bool
    {
        if ($request->headers->has('X-Inertia')) {
            return $request->isMethod('GET') && $request->headers->has('X-Inertia-Partial-Component');
        }

        return $request->expectsJson() && ! $request->routeIs(...self::SIGN_IN);
    }

    /**
     * The answer to such a request when it arrives with the id of a session that has just ended: nothing ran, no
     * cookie, no sign-in of "remember me". The browser holds the newer cookie, or gets one with its next page load,
     * so the interface sends it once more. It says nothing to anyone who does not hold that id.
     */
    public static function refuse(Request $request): JsonResponse
    {
        return new JsonResponse(
            ['error' => self::ERROR, 'message' => (string) __('session.replaced', [], SetLocale::ofBrowser($request))],
            409,
            [self::HEADER => 'replaced'],
        );
    }
}
