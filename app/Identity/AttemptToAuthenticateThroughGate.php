<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Models\User;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;

/**
 * Fortify's last step of the password sign-in, signing in through SignInGate instead of the guard (bound in
 * FortifyServiceProvider).
 */
final class AttemptToAuthenticateThroughGate extends AttemptToAuthenticate
{
    public function __construct(StatefulGuard $guard, LoginRateLimiter $limiter, private readonly SignInGate $gate)
    {
        parent::__construct($guard, $limiter);
    }

    /**
     * @param  Request  $request
     * @param  callable  $next
     */
    public function handle($request, $next): mixed
    {
        // The callback keeps its answer for the request: the password is checked once.
        $callback = Fortify::$authenticateUsingCallback;
        $user = $callback === null ? null : $callback($request);
        if (! $user instanceof User) {
            return parent::handle($request, $next);
        }
        try {
            $this->gate->enter($user, SignInWay::password($user), $request->boolean('remember'));
        } catch (SignInRefused $refused) {
            if ($refused->reason === SignInRefused::DISABLED) {
                throw ValidationException::withMessages([Fortify::username() => __('auth.way_disabled')]);
            }
            $this->throwFailedAuthenticationException($request);
        }

        return $next($request);
    }
}
