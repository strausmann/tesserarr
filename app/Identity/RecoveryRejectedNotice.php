<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Identity\Oidc\OidcProvider;
use App\Invitations\RecoveryHolder;
use App\Mail\OutgoingMail;
use App\Mail\RecoveryRejectedMail;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;

/**
 * Tells the holder of an account that the new way to sign in of a recovery
 * was thrown away with "that was not me" (ADR-0037), at the confirmed address
 * of the account. Under the rules of the notice about a used recovery link
 * (RecoveryUsedNotice): the job is stored together with the rejection, or
 * neither of them; it has no link, and no change of the address takes it out
 * of the queue.
 */
final class RecoveryRejectedNotice
{
    public function __construct(
        private readonly OutgoingMail $mail,
        private readonly AccountEmailPolicy $transport,
        private readonly SettingsRegistry $settings,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string  $way  DisabledSignIns::PASSWORD or ::IDENTITY
     * @param  Identity|null  $identity  the linked identity that was thrown away
     */
    public function send(User $user, RecoveryHolder $holder, string $way, ?Identity $identity): void
    {
        if ($holder->address === null || ! $this->transport->hasTransport()) {
            $this->audit->record(AuditAction::AccountMailFailed, Actor::user($user), $user, ['kind' => 'recovery_rejected', 'reason' => $holder->address === null ? 'no_address' : 'no_transport'], AuditOutcome::Denied);

            return;
        }

        $zone = (string) $this->settings->value(SettingKey::TimeZone);
        $this->mail->queueWithin($holder->address, $user->locale ?? (string) $this->settings->value(SettingKey::DefaultLocale), (new RecoveryRejectedMail(
            $user->username,
            (string) $this->settings->value(SettingKey::DisplayName),
            now()->setTimezone($zone !== '' ? $zone : 'UTC')->format('Y-m-d H:i T'),
            $identity === null ? $way : $identity->method,
            $identity === null ? null : (OidcProvider::namesByKey(collect([$identity->provider_key]))[$identity->provider_key] ?? null),
            $holder->pgpKey,
        ))->forAccount($user->id)->withSuppliedKey());
    }
}
