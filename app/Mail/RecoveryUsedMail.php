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
 * Tells the holder of an account that a recovery link was used, when, and
 * which way to sign in it set up (ADR-0037). It carries no link. Its key is
 * the one the account had before (withSuppliedKey): whoever used the link
 * cannot seal it to their own.
 */
final class RecoveryUsedMail extends Mailable implements EncryptableMail, ShouldBeEncrypted, ShouldQueue
{
    use ComposesAppMail, Queueable, SerializesModels, TranslatesDeliveryFailures;

    public function __construct(
        public readonly string $username,
        public readonly string $instance,
        public readonly string $when,
        public readonly string $method,
        public readonly ?string $provider = null,
        #[SensitiveParameter] public readonly ?string $pgpKey = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.recovery_used.subject', ['instance' => $this->instance]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.recovery-used');
    }

    protected function recipientKey(): ?string
    {
        return $this->pgpKey;
    }
}
