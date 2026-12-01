<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Mfa\ConfirmationProofs;
use App\Mfa\SecurityAction;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a security change through only with a fresh second factor for
 * exactly that change (ConfirmationProof; Spec, "Bestätigung von
 * Sicherheitsänderungen"). Without one: 403 `confirmation_required` for a
 * request that wants JSON, otherwise back with an error under
 * `confirmation`; the interface asks for the factor first (lib/confirmation.ts).
 *
 * Used two ways:
 * - as route middleware on our routes: `confirmed:<action>[,<mode>]`;
 * - in the `web` group without parameters, for the routes Fortify
 *   registers (passkeys, TOTP, password): ROUTES names them.
 *
 * Modes: `consume` (one request, the proof is used up), `begin` (the first
 * request of a change in several steps uses it up and opens the flow),
 * `within` (a later step, needs the open flow), `end` (the last step,
 * closes it). `within` may name several actions separated by `|`.
 */
final class RequireConfirmation
{
    public const ALIAS = 'confirmed';

    /** @var array<string, array{string, string}> route name => [action(s), mode] */
    public const ROUTES = [
        'passkey.registration-options' => ['add_passkey', 'begin'],
        'passkey.store' => ['add_passkey', 'end'],
        'passkey.destroy' => ['remove_passkey', 'consume'],
        'two-factor.enable' => ['setup_totp', 'begin'],
        'two-factor.qr-code' => ['setup_totp', 'within'],
        'two-factor.secret-key' => ['setup_totp', 'within'],
        'two-factor.confirm' => ['setup_totp', 'within'],
        'two-factor.disable' => ['remove_totp', 'consume'],
        'two-factor.regenerate-recovery-codes' => ['regenerate_recovery_codes', 'begin'],
        'two-factor.recovery-codes' => ['setup_totp|regenerate_recovery_codes', 'within'],
        'user-password.update' => ['change_password', 'consume'],
    ];

    public function __construct(private readonly ConfirmationProofs $proofs) {}

    public function handle(Request $request, Closure $next, ?string $action = null, string $mode = 'consume'): Response
    {
        if ($action === null) {
            $rule = self::ROUTES[(string) $request->route()?->getName()] ?? null;
            if ($rule === null) {
                return $next($request);
            }
            [$action, $mode] = $rule;
        }

        $user = $request->user();
        $actions = array_map(SecurityAction::from(...), explode('|', $action));
        if (! $user instanceof User || ! $this->passes($request, $user, $actions, $mode)) {
            return $this->refuse($request, $actions[0]);
        }

        return $next($request);
    }

    /** @param  list<SecurityAction>  $actions */
    private function passes(Request $request, User $user, array $actions, string $mode): bool
    {
        $session = $request->session();
        foreach ($actions as $action) {
            $passed = match ($mode) {
                'consume' => $this->proofs->consume($session, $user, $action) !== null,
                'begin' => $this->proofs->begin($session, $user, $action),
                'within' => $this->proofs->within($session, $user, $action),
                'end' => $this->proofs->end($session, $user, $action),
                default => false,
            };
            if ($passed) {
                return true;
            }
        }

        return false;
    }

    private function refuse(Request $request, SecurityAction $action): Response
    {
        $message = __('confirmation.required');
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['error' => 'confirmation_required', 'action' => $action->value, 'message' => $message], 403);
        }

        return back()->withErrors(['confirmation' => $message]);
    }
}
