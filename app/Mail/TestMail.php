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
 * The test mail of the settings page, sent at once (not queued) to the
 * operator's own confirmed address, so the page can say whether it went out.
 * Encrypted to the operator's key when there is one.
 */
final class TestMail extends Mailable implements EncryptableMail, ShouldBeEncrypted, ShouldQueue
{
    use ComposesAppMail, Queueable, SerializesModels, TranslatesDeliveryFailures;

    public function __construct(
        public readonly string $instance,
        public readonly string $transport,
        #[SensitiveParameter] public readonly ?string $pgpKey = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.test.subject', ['instance' => $this->instance]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.test');
    }

    protected function recipientKey(): ?string
    {
        return $this->pgpKey;
    }
}
