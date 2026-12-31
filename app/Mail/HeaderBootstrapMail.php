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
 * Tells the holder that the first second factor of the account was set up
 * with a portal (header) sign-in as the only proof (task 15): a header entry
 * needs no interaction, so somebody with access to an open portal session may
 * have done it. Names no address and no header data. Queued encrypted, PGP
 * when the account has a key.
 */
final class HeaderBootstrapMail extends Mailable implements EncryptableMail, ShouldBeEncrypted, ShouldQueue
{
    use ComposesAppMail, Queueable, SerializesModels, TranslatesDeliveryFailures;

    public function __construct(
        public readonly string $username,
        #[SensitiveParameter] public readonly ?string $pgpKey = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.header_bootstrap.subject'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.header-bootstrap');
    }

    protected function recipientKey(): ?string
    {
        return $this->pgpKey;
    }
}
