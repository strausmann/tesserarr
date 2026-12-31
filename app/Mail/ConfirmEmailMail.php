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
 * The single-use link that confirms an account address (task 8a), sent to the
 * new address. Queued encrypted (ShouldBeEncrypted): the job holds the
 * recipient and the link. Encrypted to the account's key when it has one
 * (task 10a).
 */
final class ConfirmEmailMail extends Mailable implements EncryptableMail, ShouldBeEncrypted, ShouldQueue
{
    use ComposesAppMail, Queueable, SerializesModels, TranslatesDeliveryFailures;

    public function __construct(
        public readonly string $url,
        public readonly int $minutes,
        public readonly string $username,
        #[SensitiveParameter] public readonly ?string $pgpKey = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.confirm.subject'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.confirm-email');
    }

    protected function recipientKey(): ?string
    {
        return $this->pgpKey;
    }
}
