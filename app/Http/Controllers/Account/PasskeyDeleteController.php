<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\SelfService;
use App\Identity\HostSessionGuard;
use App\Identity\LastLoginMethodProtected;
use App\Identity\LoginMethodGuard;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Contracts\PasskeyDeletedResponse;
use Laravel\Passkeys\Passkey;
use Symfony\Component\HttpFoundation\Response;

/**
 * `DELETE /user/passkeys/{passkey}` (route `passkey.destroy`): Fortify's
 * controller deleted without asking whether another way to sign in is left.
 * This one runs the same action (DeletePasskey, with its PasskeyDeleted
 * event) inside LoginMethodGuard::assertKeepsOne (task 16): an account never
 * removes its last sign-in method, also not with a passkey removal and an
 * unlinking at the same moment.
 *
 * The confirmation (`remove_passkey`) and the rule for a required second
 * factor (KeepRequiredSecondFactor) are middleware of the `web` group, found
 * by the route name; they run before this controller as before.
 */
#[SelfService]
final class PasskeyDeleteController extends Controller
{
    public function destroy(Request $request, Passkey $passkey, DeletePasskey $delete, LoginMethodGuard $guard, #[CurrentUser] User $user): Response
    {
        // Another account's passkey is no passkey here: the same 404 as an unknown id (and as an identity).
        abort_unless((int) $passkey->user_id === (int) $user->getKey(), 404);

        try {
            $guard->assertKeepsOne($user, function () use ($delete, $user, $passkey): void {
                $delete($user, $passkey);
                HostSessionGuard::replaceRememberOf(Auth::guard('web'), $user);
            });
        } catch (LastLoginMethodProtected) {
            return UnlinkIdentityController::lastMethod($request);
        }

        return app(PasskeyDeletedResponse::class)->toResponse($request);
    }
}
