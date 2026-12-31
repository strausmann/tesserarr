<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use SensitiveParameter;

/**
 * An invitation for a new account (task 10a, Spec 9.1 "auf Wunsch per
 * Mail"). The queued job holds the recipient, the link and the key; it is
 * encrypted (ShouldBeEncrypted) and exists nowhere else: the address and the
 * key of a person without an account are not stored with the invitation.
 */
final class InvitationMail extends Mailable implements EncryptableMail, ShouldBeEncrypted, ShouldQueue
{
    use ComposesAppMail, Queueable, RecordsUndeliveredInvitation, SerializesModels, TranslatesDeliveryFailures;

    public function __construct(
        #[SensitiveParameter] public readonly string $url,
        public readonly string $expires,
        public readonly string $instance,
        #[SensitiveParameter] public readonly ?string $pgpKey = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.invitation.subject', ['instance' => $this->instance]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.invitation');
    }

    protected function dropped(string $reason): void
    {
        $this->recordUndelivered($reason);
    }

    /** An invitee has no account: what did not go out is written about the invitation. */
    public function withdrawn(string $reason): void
    {
        $this->recordUndelivered($reason);
    }

    protected function takenBack(): ?string
    {
        return $this->invitationRevoked() ? 'revoked' : null;
    }

    protected function recipientKey(): ?string
    {
        return $this->pgpKey;
    }
}
