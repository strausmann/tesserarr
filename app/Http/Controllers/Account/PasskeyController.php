<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\RenamePasskeyRequest;
use App\Http\SelfService;
use App\Mfa\LiveSession;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Laravel\Passkeys\Passkey;

/**
 * Renames an own passkey (Account.dc.html, "Gerätename"; task 11). Behind a
 * fresh second factor for exactly this change (`confirmed:rename_passkey`).
 * Adding and removing go through Fortify's routes, protected the same way
 * (RequireConfirmation::ROUTES).
 */
#[SelfService]
final class PasskeyController extends Controller
{
    public function rename(RenamePasskeyRequest $request, Passkey $passkey, #[CurrentUser] User $user): RedirectResponse
    {
        $name = trim((string) $request->validated()['name']);

        LiveSession::write(function () use ($passkey, $name, $user): void {
            $passkey->forceFill(['name' => $name])->save();
            // The id only: the name is what the person typed (task 12, every factor change logged).
            app(AuditLogger::class)->record(AuditAction::PasskeyRenamed, Actor::user($user), $user, ['passkey' => (int) $passkey->getKey()]);
        });

        return back();
    }
}
