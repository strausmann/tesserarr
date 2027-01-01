<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\UpdatePgpKeyRequest;
use App\Http\SelfService;
use App\Identity\WaitingRecovery;
use App\Mail\InvalidRecipientKey;
use App\Mail\RecipientKey;
use App\Mfa\LiveSession;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The own PGP public key (task 10a, Account.dc.html, "Encryption"): mail to
 * the account (invitations, recovery, confirmation links) is encrypted to it.
 * The key holds the address, so it is stored encrypted and never sent back to
 * the page; the page shows its fingerprint. Logged without the key.
 */
#[SelfService]
final class PgpKeyController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly WaitingRecovery $waiting,
    ) {}

    public function update(UpdatePgpKeyRequest $request, #[CurrentUser] User $user): RedirectResponse
    {
        $armored = $request->validated()['pgp_public_key'];
        try {
            $key = RecipientKey::fromArmored((string) $armored);
        } catch (InvalidRecipientKey $invalid) {
            throw ValidationException::withMessages(['pgp_public_key' => __('pgp.invalid.'.$invalid->reason)]);
        }

        // Under the account row: a recovery that lands now must not be followed by the key of who held the account.
        LiveSession::write(function () use ($user, $key): void {
            $this->refuseWhileWaiting($user);
            $user->forceFill(['pgp_public_key' => $key->armored, 'pgp_key_facts' => json_encode($key->facts->toArray())])->save();
            $this->audit->record(AuditAction::PgpKeySet, Actor::user($user), $user);
        });

        return back();
    }

    public function destroy(#[CurrentUser] User $user): RedirectResponse
    {
        LiveSession::write(function () use ($user): void {
            $this->refuseWhileWaiting($user);
            $user->forceFill(['pgp_public_key' => null, 'pgp_key_facts' => null])->save();
            $this->audit->record(AuditAction::PgpKeyRemoved, Actor::user($user), $user);
        });

        return back();
    }

    /** The owner goes on without a key: the hold of a restore ends and the setting for accounts without one applies. */
    public function release(#[CurrentUser] User $user): RedirectResponse
    {
        if ($user->mail_held_at !== null) {
            // Under the account row too: it lets mail go out unencrypted, to whatever address the account has then.
            LiveSession::write(function () use ($user): void {
                $this->refuseWhileWaiting($user);
                $user->forceFill(['mail_held_at' => null])->save();
                $this->audit->record(AuditAction::PgpHoldReleased, Actor::user($user), $user);
            });
            Inertia::flash('toast', ['type' => 'success', 'message' => __('account.pgp.hold.released')]);
        }

        return back();
    }

    /** The key mail is sealed to stays while a recovery of the account waits (ADR-0037). Under the account row. */
    private function refuseWhileWaiting(User $user): void
    {
        if ($this->waiting->bars($user, Actor::user($user))) {
            throw ValidationException::withMessages(['pgp_public_key' => __('account.recovery.contact_locked')]);
        }
    }
}
