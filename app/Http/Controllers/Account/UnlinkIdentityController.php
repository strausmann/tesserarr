<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireConfirmation;
use App\Http\SelfService;
use App\Identity\Identity;
use App\Identity\IdentityLinker;
use App\Identity\LastLoginMethodProtected;
use App\Identity\LinkRefused;
use App\Mfa\ConfirmationProofs;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets one of the own sign-in methods go (Account.dc.html, "Anmeldeweg
 * lösen"; task 16). Behind a fresh second factor for exactly this change
 * (`link_identity`, used up here and handed to IdentityLinker::unlink()),
 * and never the last way into the account (LoginMethodGuard).
 */
#[SelfService]
final class UnlinkIdentityController extends Controller
{
    public function __construct(
        private readonly ConfirmationProofs $proofs,
        private readonly IdentityLinker $linker,
    ) {}

    public function destroy(Request $request, Identity $identity, #[CurrentUser] User $user): Response
    {
        // Another account's identity is no identity here: the same 404 as an unknown one.
        abort_unless((int) $identity->user_id === (int) $user->getKey(), 404);

        $proof = $this->proofs->consume($request->session(), $user, SecurityAction::LinkIdentity);
        if ($proof === null) {
            return RequireConfirmation::refusal($request, SecurityAction::LinkIdentity);
        }

        try {
            $this->linker->unlink($user, $proof, $identity);
        } catch (LastLoginMethodProtected) {
            return self::lastMethod($request);
        } catch (LinkRefused $refused) {
            return back()->withErrors(['link' => $refused->shown()]);
        }

        return back();
    }

    /** The refusal that keeps the last way in: 422 `last_login_method`. */
    public static function lastMethod(Request $request): Response
    {
        $message = __('identities.last_method');
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['error' => 'last_login_method', 'message' => $message], 422);
        }

        return back()->withErrors(['login_method' => $message]);
    }
}
