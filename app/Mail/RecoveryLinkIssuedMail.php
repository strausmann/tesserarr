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
 * Tells the holder of an account that a recovery link was issued for it
 * (ADR-0030). It carries no link, so whoever reads it gains nothing. Queued
 * encrypted, PGP when the account has a key.
 *
 * Its job is written in the transaction of the link (OutgoingMail::queueWithin); the worker judges the key the
 * account has then (ComposesAppMail) and records how it ended (RecordsMailOutcome).
 */
final class RecoveryLinkIssuedMail extends Mailable implements EncryptableMail, ShouldBeEncrypted, ShouldQueue
{
    use ComposesAppMail, Queueable, SerializesModels, TranslatesDeliveryFailures;

    public function __construct(
        public readonly string $username,
        public readonly string $instance,
        #[SensitiveParameter] public readonly ?string $pgpKey = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.recovery_issued.subject', ['instance' => $this->instance]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.recovery-link-issued');
    }

    protected function recipientKey(): ?string
    {
        return $this->pgpKey;
    }
}
