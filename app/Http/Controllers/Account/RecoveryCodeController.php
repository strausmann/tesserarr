<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\SelfService;
use App\Mfa\RecoveryCodes;
use App\Mfa\RecoveryCodeView;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The own recovery codes (task 12, Account.dc.html "Wiederherstellungscodes",
 * Spec 9.3). A new set needs a fresh second factor
 * (`confirmed:regenerate_recovery_codes`) and is shown once on the next
 * visit of the page; afterwards the page shows how many are left, never a
 * code. Replaces Fortify's routes, which read the codes again at any time.
 */
#[SelfService]
final class RecoveryCodeController extends Controller
{
    public function __construct(private readonly RecoveryCodes $codes) {}

    public function show(Request $request, #[CurrentUser] User $user): Response
    {
        $new = RecoveryCodeView::take($request->session());
        $response = Inertia::render('account/RecoveryCodes', [
            'codes' => $new,
            'remaining' => $this->codes->remaining($user),
            'total' => RecoveryCodes::COUNT,
        ])->toResponse($request);
        // The codes are shown once and kept by no cache.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function regenerate(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        // The set records the factor it was made with: the app, else the first passkey.
        $passkey = $user->passkeys()->orderBy('id')->value('id');
        [$factor, $ref] = match (true) {
            $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null => ['totp', 'totp'],
            $passkey !== null => ['passkey', (string) $passkey],
            default => [null, null],
        };
        if ($factor === null || $ref === null) {
            return back()->withErrors(['recovery_codes' => __('mfa.codes_need_factor')]);
        }

        RecoveryCodeView::offer($request->session(), $this->codes->regenerate($user, $factor, $ref));

        return redirect()->route('account.recovery-codes');
    }
}
