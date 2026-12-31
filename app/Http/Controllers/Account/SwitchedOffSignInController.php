<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\AcceptRecoveryRequest;
use App\Http\Requests\Account\RejectRecoveryRequest;
use App\Http\SelfService;
use App\Identity\DisabledSignIns;
use App\Identity\Identity;
use App\Identity\LastLoginMethodProtected;
use App\Mfa\LiveSession;
use App\Mfa\SessionAuthContext;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

/**
 * What the holder does with the ways to sign in a recovery switched off
 * (ADR-0037): allow one again, remove it, and close the notice. Allowing and
 * removing use up a fresh confirmation (`allow_sign_in`). A switched-off
 * passkey is removed like any passkey (passkey.destroy): it is still a second
 * factor, with the rules of one.
 *
 * While a recovery waits for the second factor, the holder says whether it
 * was theirs (`answer_recovery`): accepting takes effect for a session that
 * signed in with the noted way, rejecting removes that way.
 */
#[SelfService]
final class SwitchedOffSignInController extends Controller
{
    public function __construct(
        private readonly DisabledSignIns $disabled,
        private readonly AuditLogger $audit,
    ) {}

    public function allow(#[CurrentUser] User $user, string $way, int $id = 0): RedirectResponse
    {
        LiveSession::write(function () use ($user, $way, $id): void {
            LiveSession::lockAccount($user);
            abort_unless($this->disabled->enable($user, $way, $way === DisabledSignIns::PASSWORD ? null : $id), 404);
            $this->audit->record(AuditAction::SignInAllowed, Actor::user($user), $user, ['way' => $way]);
        });

        return back();
    }

    public function destroy(#[CurrentUser] User $user, string $way, int $id = 0): RedirectResponse
    {
        LiveSession::write(function () use ($user, $way, $id): void {
            LiveSession::lockAccount($user);
            // Only what is switched off: removing it takes no way to sign in.
            if ($way === DisabledSignIns::PASSWORD) {
                abort_unless($this->disabled->password($user), 404);
                $user->forceFill(['password' => null, 'password_disabled_at' => null])->save();
                $this->audit->record(AuditAction::PasswordRemoved, Actor::user($user), $user);

                return;
            }
            $identity = Identity::query()->whereKey($id)->where('user_id', $user->getKey())->whereNotNull('disabled_at')->first();
            abort_if($identity === null, 404);
            $identity->delete();
            $this->audit->record(AuditAction::IdentityUnlinked, Actor::user($user), $user, ['method' => $identity->method, 'identity' => $id]);
        });

        return back();
    }

    /** "That was me" (ADR-0037). The door has done it already where this session signed in with the noted way. */
    public function accept(AcceptRecoveryRequest $request, #[CurrentUser] User $user): RedirectResponse
    {
        $this->disabled->proved($user, SessionAuthContext::of($request->session(), $user), $request->session());

        return back();
    }

    /** "That was not me" (ADR-0037). */
    public function reject(RejectRecoveryRequest $request, #[CurrentUser] User $user): RedirectResponse
    {
        try {
            $this->disabled->reject($user, $request->session());
        } catch (LastLoginMethodProtected) {
            return back()->withErrors(['recovery' => __('account.recovery.reject_last')]);
        }

        return back();
    }

    /** "Checked": closes the notice, once nothing is switched off and nothing waits. */
    public function reviewed(#[CurrentUser] User $user): RedirectResponse
    {
        abort_if($this->disabled->entries($user) !== [] || $this->disabled->pending($user) !== null, 409);
        LiveSession::write(function () use ($user): void {
            $user->forceFill(['recovery_review_at' => null])->save();
            $this->audit->record(AuditAction::RecoveryReviewed, Actor::user($user), $user);
        });

        return back();
    }
}
