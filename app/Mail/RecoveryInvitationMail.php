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
 * A recovery invitation (Spec 9.3), sent to the confirmed address of the
 * account it opens, encrypted to the account's key when it has one. Queued
 * encrypted.
 */
final class RecoveryInvitationMail extends Mailable implements EncryptableMail, ShouldBeEncrypted, ShouldQueue
{
    use ComposesAppMail, Queueable, RecordsUndeliveredInvitation, SerializesModels, TranslatesDeliveryFailures;

    public function __construct(
        #[SensitiveParameter] public readonly string $url,
        public readonly string $expires,
        public readonly string $instance,
        public readonly string $username,
        #[SensitiveParameter] public readonly ?string $pgpKey = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.recovery.subject', ['instance' => $this->instance]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.recovery-invitation');
    }

    protected function dropped(string $reason): void
    {
        $this->recordUndelivered($reason);
    }

    protected function recipientKey(): ?string
    {
        return $this->pgpKey;
    }
}
