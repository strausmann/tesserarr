<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Mail\InvalidRecipientKey;
use App\Mail\OutgoingMail;
use App\Mail\RecipientKey;
use App\Mail\RecoveryLinkIssuedMail;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;
use Illuminate\Support\Facades\DB;

/**
 * Every recovery link is announced to the confirmed address of the account it
 * opens, whoever issued it and however it is passed on (ADR-0030). The mail
 * has no link. Without a confirmed address or a transport nothing is sent; a
 * key that no longer encrypts withholds it, like every other mail, and the audit log says so. A check that did
 * not come to an end says nothing about the key: the mail is queued and the worker checks again.
 */
final class RecoveryNotice
{
    public function __construct(
        private readonly OutgoingMail $mail,
        private readonly AccountEmailPolicy $transport,
        private readonly SettingsRegistry $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function send(int $userId, Actor $by): void
    {
        // Called while the link is being made: the key is checked and the mail queued once the outermost transaction
        // has committed, so that no lock waits for the check (KeyCheck refuses inside one) and a change that fails
        // announces nothing.
        DB::afterCommit(fn () => $this->announce($userId, $by));
    }

    private function announce(int $userId, Actor $by): void
    {
        $user = User::query()->find($userId);
        $address = $user?->confirmedEmail();
        if ($user === null || $address === null || ! $this->transport->hasTransport()) {
            return;
        }
        if ($user->pgp_public_key !== null) {
            try {
                RecipientKey::assertUsable($user->pgp_public_key);
            } catch (InvalidRecipientKey $invalid) {
                $this->audit->record(AuditAction::MailWithheldNoKey, $by, $user, ['kind' => 'recovery_notice', 'reason' => $invalid->reason]);

                return;
            }
        }

        $this->mail->queue($address, $user->locale ?? (string) $this->settings->value(SettingKey::DefaultLocale), (new RecoveryLinkIssuedMail(
            $user->username,
            (string) $this->settings->value(SettingKey::DisplayName),
            $user->pgp_public_key,
        ))->forAccount($user->id));
    }
}
