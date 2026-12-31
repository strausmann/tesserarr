<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Mail\OutgoingMail;
use App\Mail\RecoveryLinkIssuedMail;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;

/**
 * Every recovery link is announced to the confirmed address of the account it
 * opens, whoever issued it and however it is passed on (ADR-0030). The mail
 * has no link. The job is stored together with the link, or neither of them.
 * The audit log says how it ended: here when there is nothing to send it to,
 * else by the mail itself (RecoveryLinkIssuedMail).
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
        // Called while the link is being made: the job is written in that transaction. The key is not checked here (no
        // lock waits for a check, and KeyCheck refuses inside a transaction); the worker does that and writes down how
        // the mail ended (RecoveryLinkIssuedMail).
        $user = User::query()->find($userId);
        if ($user === null) {
            return;
        }
        $address = $user->confirmedEmail();
        if ($address === null || ! $this->transport->hasTransport()) {
            $this->audit->record(AuditAction::AccountMailFailed, $by, $user, ['kind' => 'recovery_link_issued', 'reason' => $address === null ? 'no_address' : 'no_transport'], AuditOutcome::Denied);

            return;
        }

        $this->mail->queueWithin($address, $user->locale ?? (string) $this->settings->value(SettingKey::DefaultLocale), (new RecoveryLinkIssuedMail(
            $user->username,
            (string) $this->settings->value(SettingKey::DisplayName),
            $user->pgp_public_key,
        ))->forAccount($user->id));
    }
}
