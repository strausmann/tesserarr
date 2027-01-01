<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Throttle\AddressKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * How many new sessions one address may start. Not in a middleware group: StartSession alone knows that a request
 * found nothing stored and is about to make a row, and calls it then (App\Session\StartSession).
 */
final class LimitNewSessions
{
    public const PER_MINUTE = 600;

    /** @throws TooManyRequestsHttpException */
    public static function count(Request $request): void
    {
        $key = 'new-session:'.AddressKey::of((string) $request->ip());
        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            // The language of the status page is not chosen yet here (SetLocale runs behind the session).
            App::setLocale(SetLocale::ofBrowser($request));

            throw new TooManyRequestsHttpException(RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key);
    }
}
