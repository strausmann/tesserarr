<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Mfa\ConfirmationProofs;
use App\Mfa\SecurityAction;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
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
 * Modes: `consume` (one request, the proof is used up before the request
 * runs; a route with a FormRequest has it validated first, so a refused
 * form does not cost the proof: task review M5. Nothing is ever given back:
 * a ValidationException thrown later may follow a side effect), `begin` (the first
 * request of a change in several steps uses it up and opens the flow),
 * `within` (a later step, needs the open flow), `end` (the last step,
 * closes it, once), `view` (one look at what a confirmed change made, see
 * VIEW_AFTER). `within` may name several actions separated by `|`.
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
        // The first code that Fortify accepts ends the set-up: secret and QR
        // code are closed after it (task review M1). A wrong code keeps the
        // flow open for the next try (Codex review): `within` before, the end
        // once the response succeeded (END_AFTER).
        'two-factor.confirm' => ['setup_totp', 'within'],
        'two-factor.disable' => ['remove_totp', 'consume'],
        'two-factor.regenerate-recovery-codes' => ['regenerate_recovery_codes', 'consume'],
        'two-factor.recovery-codes' => ['regenerate_recovery_codes', 'view'],
        'user-password.update' => ['change_password', 'consume'],
    ];

    /**
     * Route name => the action whose flow ends once the request succeeded, for
     * a last step whose own check can fail without an effect (a wrong TOTP
     * code). Two parallel valid codes both confirm the same secret.
     */
    public const END_AFTER = [
        'two-factor.confirm' => 'setup_totp',
    ];

    /** Route name => the action whose result may be looked at once after it succeeded. */
    public const VIEW_AFTER = [
        'two-factor.regenerate-recovery-codes' => 'regenerate_recovery_codes',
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
        $consumed = null;
        if ($user instanceof User && $mode === 'consume' && $this->hasProof($request, $user, $actions)) {
            // Validate the form first (its FormRequest), then use the proof up.
            $this->validateForm($request);
            // Used up before the request runs, so two parallel requests cannot share it.
            foreach ($actions as $one) {
                $consumed ??= $this->proofs->consume($request->session(), $user, $one);
            }
        }
        if (! $user instanceof User || ($mode === 'consume' ? $consumed === null : ! $this->passes($request, $user, $actions, $mode))) {
            return $this->refuse($request, $actions[0]);
        }

        $response = $next($request);
        if ($mode === 'view') {
            // What a view shows (new recovery codes) is kept by no cache (re-review N4).
            $response->headers->set('Cache-Control', 'no-store, private');
        }
        $ends = self::END_AFTER[(string) $request->route()?->getName()] ?? null;
        if ($ends !== null && $response->getStatusCode() < 400 && ! (($response->exception ?? null) instanceof \Throwable)) {
            $this->proofs->end($request->session(), $user, SecurityAction::from($ends));
        }
        $view = self::VIEW_AFTER[(string) $request->route()?->getName()] ?? null;
        if ($view !== null && $response->getStatusCode() < 400) {
            $this->proofs->allowView($request->session(), $user, SecurityAction::from($view));
        }

        return $response;
    }

    /** @param  list<SecurityAction>  $actions */
    private function hasProof(Request $request, User $user, array $actions): bool
    {
        foreach ($actions as $action) {
            if ($this->proofs->has($request->session(), $user, $action)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Runs the validation of the route's FormRequest now, before the proof is
     * used up: a ValidationException from here leaves the proof where it
     * was. The controller validates again when it resolves the request; that
     * is the price of keeping the proof safe from a later exception.
     */
    private function validateForm(Request $request): void
    {
        foreach ($request->route()?->signatureParameters(['subClass' => FormRequest::class]) ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin()) {
                app($type->getName());
            }
        }
    }

    /** @param  list<SecurityAction>  $actions */
    private function passes(Request $request, User $user, array $actions, string $mode): bool
    {
        $session = $request->session();
        foreach ($actions as $action) {
            $passed = match ($mode) {
                'begin' => $this->proofs->begin($session, $user, $action),
                'within' => $this->proofs->within($session, $user, $action),
                'end' => $this->proofs->end($session, $user, $action),
                'view' => $this->proofs->view($session, $user, $action),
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
