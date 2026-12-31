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
 * Tells the holder that an OIDC sign-in was bound to the account through its
 * confirmed address (task 13, Spec 16.17 a): which provider (its display
 * name), and what to do when it was not them. Names no address and no
 * subject. Queued encrypted, PGP when the account has a key.
 */
final class IdentityAutoLinkedMail extends Mailable implements EncryptableMail, ShouldBeEncrypted, ShouldQueue
{
    use ComposesAppMail, Queueable, SerializesModels, TranslatesDeliveryFailures;

    public function __construct(
        public readonly string $username,
        public readonly string $provider,
        #[SensitiveParameter] public readonly ?string $pgpKey = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.auto_linked.subject'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.identity-auto-linked');
    }

    protected function recipientKey(): ?string
    {
        return $this->pgpKey;
    }
}
