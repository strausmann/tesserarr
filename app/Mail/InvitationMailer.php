<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Invitations\IssuedInvitation;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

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
        private readonly OutgoingMail $outgoing,
        private readonly SettingsRegistry $registry,
        private readonly AccountEmailPolicy $transport,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The invitation is committed and its link exists only in the answer of this request, so nothing that fails on the
     * way to the queue may end the request: the caller hands out the link and says that no mail was sent.
     */
    public function send(IssuedInvitation $issued, #[SensitiveParameter] ?string $email, ?RecipientKey $key, Actor $by): MailDelivery
    {
        try {
            return $this->deliver($issued, $email, $key, $by);
        } catch (Throwable $failed) {
            $this->recordNotQueued($issued->invitation, $by, $failed);

            return MailDelivery::QueueFailed;
        }
    }

    private function deliver(IssuedInvitation $issued, #[SensitiveParameter] ?string $email, ?RecipientKey $key, Actor $by): MailDelivery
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
        if ($armored === null && ! $this->outgoing->allowsPlainText($account?->id)) {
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
        if ($key !== null) {
            $mail->withSuppliedKey();
        }
        $mail->forInvitation((int) $invitation->getKey());
        $this->outgoing->queue($email, $locale, $mail);

        // The mail is on its way: a failure from here on must not be answered as "not sent".
        try {
            $this->audit->record(AuditAction::InvitationMailed, $by, $invitation, [...$context, 'encrypted' => $armored !== null]);
        } catch (Throwable $unrecorded) {
            Log::error('That the mail of an invitation was queued could not be written to the audit log.', [...$context, ...self::failure($unrecorded)]);
        }

        return $armored !== null ? MailDelivery::Encrypted : MailDelivery::Plain;
    }

    /**
     * What the log may say about a failure: its class and where it was thrown, enough to find a fault of the program.
     * Never its message, as the one of a failed insert holds its values.
     *
     * @return array{error: class-string<Throwable>, file: string, line: int}
     */
    private static function failure(Throwable $failed): array
    {
        return ['error' => $failed::class, 'file' => Str::after($failed->getFile(), base_path().DIRECTORY_SEPARATOR), 'line' => $failed->getLine()];
    }

    private function recordNotQueued(Invitation $invitation, Actor $by, Throwable $failed): void
    {
        $context = ['invitation' => (int) $invitation->getKey(), 'kind' => $invitation->kind->value];
        Log::error('The mail of an invitation could not be queued.', [...$context, ...self::failure($failed)]);
        try {
            $this->audit->record(AuditAction::InvitationMailFailed, $by, $invitation, ['invitation' => $context['invitation'], 'reason' => 'queue_failed'], AuditOutcome::Denied);
        } catch (Throwable $unrecorded) {
            // The queue and the audit log are tables of the same database.
            Log::error('That the mail of an invitation was not queued could not be written to the audit log.', [...$context, ...self::failure($unrecorded)]);
        }
    }
}
