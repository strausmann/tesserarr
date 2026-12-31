<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Identity\Identity;
use App\Identity\Oidc\OidcProvider;
use App\Mail\OutgoingMail;
use App\Mail\RecoveryUsedMail;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;

/**
 * Tells the holder of an account that a recovery link was used (ADR-0037),
 * at the address confirmed before it was. The job is stored together with the
 * redemption, or neither of them; the worker judges the key and says in the
 * audit log how it ended (ADR-0039). It has no link, and no change of the
 * address takes it out of the queue.
 */
final class RecoveryUsedNotice
{
    public function __construct(
        private readonly OutgoingMail $mail,
        private readonly AccountEmailPolicy $transport,
        private readonly SettingsRegistry $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function send(User $user, RecoveryHolder $holder, Identity $identity): void
    {
        if ($holder->address === null || ! $this->transport->hasTransport()) {
            $this->audit->record(AuditAction::AccountMailFailed, Actor::user($user), $user, ['kind' => 'recovery_used', 'reason' => $holder->address === null ? 'no_address' : 'no_transport'], AuditOutcome::Denied);

            return;
        }

        $zone = (string) $this->settings->value(SettingKey::TimeZone);
        $this->mail->queueWithin($holder->address, $user->locale ?? (string) $this->settings->value(SettingKey::DefaultLocale), (new RecoveryUsedMail(
            $user->username,
            (string) $this->settings->value(SettingKey::DisplayName),
            now()->setTimezone($zone !== '' ? $zone : 'UTC')->format('Y-m-d H:i T'),
            $identity->method,
            OidcProvider::namesByKey(collect([$identity->provider_key]))[$identity->provider_key] ?? null,
            $holder->pgpKey,
        ))->forAccount($user->id)->withSuppliedKey());
    }
}
