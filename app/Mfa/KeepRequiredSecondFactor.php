<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Passkey;
use Symfony\Component\HttpFoundation\Response;

/**
 * An account that needs a second factor (MfaPolicy) does not remove its last
 * one itself (task 12): removing the authenticator app or a passkey is
 * refused (422 `last_second_factor`) when nothing else would be left. Set up
 * the other first. The way out for a lost device is the operator's reset
 * with a recovery invitation (FactorReset).
 *
 * In the `web` group, for the Fortify routes in ROUTES (by name).
 */
final class KeepRequiredSecondFactor
{
    public const ROUTES = ['two-factor.disable', 'passkey.destroy'];

    public function __construct(private readonly MfaPolicy $policy) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $route = $request->route();
        if (! $user instanceof User || ! in_array((string) $route?->getName(), self::ROUTES, true) || ! $this->policy->requiredFor($user)) {
            return $next($request);
        }

        // Count and remove under the account row (Codex review): two sessions
        // removing one passkey each would otherwise both see the other one left.
        return DB::transaction(function () use ($request, $next, $user, $route): Response {
            // The account row, and the sign-in of this request still standing (ADR-0030).
            LiveSession::lockAccount($user);
            if ($this->leftAfter($user, (string) $route?->getName(), $route?->parameter('passkey')) > 0) {
                return $next($request);
            }

            return $this->refuse($request);
        });
    }

    private function refuse(Request $request): Response
    {
        $message = __('mfa.last_factor');
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['error' => 'last_second_factor', 'message' => $message], 422);
        }

        return back()->withErrors(['second_factor' => $message]);
    }

    /** How many second factors $user would have after the request, read fresh under the lock. */
    private function leftAfter(User $user, string $route, mixed $passkey): int
    {
        $user->refresh();
        $totp = $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null ? 1 : 0;
        $passkeys = $user->passkeys()->count();
        if ($route === 'two-factor.disable') {
            return $passkeys;
        }
        $id = $passkey instanceof Passkey ? $passkey->getKey() : $passkey;
        $own = $user->passkeys()->whereKey($id)->exists() ? 1 : 0;

        return $totp + $passkeys - $own;
    }
}
