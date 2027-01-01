<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Mfa\SignInEpoch;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends the session of a locked account on its next request. The Authorizer
 * refuses every permission of a locked account anyway; this also closes the
 * self-service pages and the session itself. The lock is read from the
 * database on every request (User::isBlocked), not from the account object
 * the guard holds, so it applies at once.
 *
 * The same for a session from before the account's sign-in epoch went up
 * (an operator reset its second factor, task 12): signed out everywhere,
 * whatever the session driver.
 */
final class SignOutLockedAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if ($user instanceof User && ($user->isBlocked() || SignInEpoch::outdated($request->session(), $user))) {
            // A locked account loses its "remember me". A session that is only out of date ends on this device alone:
            // the token is the account's, and the change that outdated this session may have given another browser a
            // new one (DisabledSignIns, ADR-0037).
            $user->isBlocked() ? Auth::guard('web')->logout() : Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['message' => 'locked'], 401)
                : redirect()->route('login');
        }

        return $next($request);
    }
}
