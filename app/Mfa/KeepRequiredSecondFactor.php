<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Identity\DisabledSignIns;
use App\Identity\LastLoginMethodProtected;
use App\Identity\LoginMethodGuard;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Passkey;
use Symfony\Component\HttpFoundation\Response;

/**
 * An account does not remove its last second factor itself
 *
 * - where it needs one (MfaPolicy, task 12), and
 * - while a recovery waits for that factor (ADR-0037): without it, whoever
 *   holds the noted way would need nothing else to take the account.
 *
 * Removing the authenticator app or a passkey is then refused (422
 * `last_second_factor`) when nothing else would be left. The way out for a
 * lost device is the operator's reset with a recovery invitation
 * (FactorReset).
 *
 * Nor does the authenticator app go where no way to sign in would be left
 * without it (422 `last_login_method`): a linked sign-in that waits for an own
 * factor is no way without one. Removing a passkey asks the same in its
 * controller.
 *
 * In the `web` group, for the Fortify routes in ROUTES (by name).
 */
final class KeepRequiredSecondFactor
{
    public const ROUTES = ['two-factor.disable', 'passkey.destroy'];

    public function __construct(
        private readonly MfaPolicy $policy,
        private readonly DisabledSignIns $disabled,
        private readonly LoginMethodGuard $loginMethods,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $route = $request->route();
        if (! $user instanceof User || ! in_array((string) $route?->getName(), self::ROUTES, true)) {
            return $next($request);
        }

        // Count and remove under the account row (Codex review): two sessions
        // removing one passkey each would otherwise both see the other one left.
        return DB::transaction(function () use ($request, $next, $user, $route): Response {
            // The account row, and the sign-in of this request still standing (ADR-0030).
            LiveSession::lockAccount($user);
            $left = $this->leftAfter($user, (string) $route?->getName(), $route?->parameter('passkey'));
            if ($left === 0 && $this->disabled->pending($user) !== null) {
                return $this->refuse($request, 'recovery_waiting', __('mfa.last_factor_recovery'));
            }
            if ($left === 0 && $this->policy->requiredFor($user)) {
                return $this->refuse($request, 'last_second_factor', __('mfa.last_factor'));
            }

            return (string) $route?->getName() === 'two-factor.disable'
                ? $this->keepingAWayIn($request, $next, $user)
                : $next($request);
        });
    }

    /** The app goes only where a way to sign in is left without it, as a passkey does (PasskeyDeleteController). */
    private function keepingAWayIn(Request $request, Closure $next, User $user): Response
    {
        $response = null;
        try {
            $this->loginMethods->assertKeepsOne($user, function () use ($request, $next, &$response): void {
                $response = $next($request);
            });
        } catch (LastLoginMethodProtected) {
            return $this->refuse($request, 'last_login_method', __('identities.last_method'));
        }

        return $response;
    }

    private function refuse(Request $request, string $error, string $message): Response
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['error' => $error, 'message' => $message], 422);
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
