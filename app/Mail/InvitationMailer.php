<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Invitations\InvitationKind;
use App\Invitations\IssuedInvitation;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\SettingKey;
use App\Settings\Settings;
use App\Settings\SettingsRegistry;
use Illuminate\Support\Facades\Mail;
use SensitiveParameter;

/**
 * Sends the link of an invitation by mail (task 10a, pre-flight K17).
 *
 * - Without an address nothing is sent; the link is shown as before.
 * - With a recipient key the mail is PGP/MIME encrypted. Without one the
 *   setting `mail.without_key` decides: send it in plain text, or withhold
 *   it (audit entry mail.withheld_no_key, the link is shown to copy).
 * - A recovery invitation goes to the confirmed address of its account and
 *   to its key, unless an address is given.
 *
 * The address and the key of a person without an account exist only in the
 * encrypted payload of the queued mail (ShouldBeEncrypted); they are not
 * stored with the invitation and never written into the audit log.
 */
final class InvitationMailer
{
    public function __construct(
        private readonly Settings $settings,
        private readonly SettingsRegistry $registry,
        private readonly AccountEmailPolicy $transport,
        private readonly AuditLogger $audit,
    ) {}

    public function send(IssuedInvitation $issued, #[SensitiveParameter] ?string $email, ?RecipientKey $key, Actor $by): MailDelivery
    {
        $invitation = $issued->invitation;
        $account = $invitation->kind === InvitationKind::Recovery ? User::query()->find($invitation->for_user_id) : null;
        // The account was removed since the invitation was issued (ADR-0025): the invitation went with it, and nothing
        // is sent, to a given address neither.
        if ($invitation->kind === InvitationKind::Recovery && $account === null) {
            return MailDelivery::None;
        }
        $email ??= $account?->confirmedEmail();
        if ($email === null || $email === '') {
            return $account !== null ? MailDelivery::NoAddress : MailDelivery::None;
        }

        $context = ['invitation' => (int) $invitation->getKey(), 'kind' => $invitation->kind->value];
        if (! $this->transport->hasTransport()) {
            // A set-up account whose sign-in was refused says so, not "none set up".
            return $this->transport->needsSignIn() ? MailDelivery::ReauthRequired : MailDelivery::NoTransport;
        }
        $armored = $key?->armored;
        if ($account !== null && $armored === null && $account->pgp_public_key !== null) {
            // The invitation is already issued: a stored key that no longer
            // encrypts withholds the mail, it never loses the link.
            try {
                $armored = RecipientKey::assertUsable($account->pgp_public_key);
            } catch (InvalidRecipientKey $invalid) {
                $this->audit->record(AuditAction::MailWithheldNoKey, $by, $invitation, [...$context, 'reason' => $invalid->reason]);

                return MailDelivery::KeyInvalid;
            }
        }
        if ($armored === null && WithoutKeyPolicy::for($this->settings, $account?->id) === WithoutKeyPolicy::Withhold) {
            $this->audit->record(AuditAction::MailWithheldNoKey, $by, $invitation, $context);

            return MailDelivery::Withheld;
        }

        $instance = (string) $this->registry->value(SettingKey::DisplayName);
        $expires = $invitation->expires_at->setTimezone((string) $this->registry->value(SettingKey::TimeZone))->format('Y-m-d H:i T');
        $mail = $account !== null
            ? new RecoveryInvitationMail($issued->url, $expires, $instance, $account->username, $armored)
            : new InvitationMail($issued->url, $expires, $instance, $armored);
        $locale = $account !== null && $account->locale !== null ? $account->locale : (string) $this->registry->value(SettingKey::DefaultLocale);

        if ($account !== null) {
            $mail->forAccount($account->id);
        }
        $mail->forInvitation((int) $invitation->getKey());
        Mail::to($email)->locale($locale)->queue($mail->afterCommit());

        $delivery = $armored !== null ? MailDelivery::Encrypted : MailDelivery::Plain;
        $this->audit->record(AuditAction::InvitationMailed, $by, $invitation, [...$context, 'encrypted' => $armored !== null]);

        return $delivery;
    }
}
