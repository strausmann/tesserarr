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
 * Tells the holder that the password sign-in of the account is paused until
 * a time (task 11, SignInPausedNotice); that a passkey still works only to
 * an account that has one (#208). Names no address and no attempt. Queued encrypted, PGP when the account has a key.
 */
final class SignInPausedMail extends Mailable implements EncryptableMail, ShouldBeEncrypted, ShouldQueue
{
    use ComposesAppMail, Queueable, SerializesModels, TranslatesDeliveryFailures;

    public function __construct(
        public readonly string $username,
        public readonly string $until,
        #[SensitiveParameter] public readonly ?string $pgpKey = null,
        public readonly bool $hasPasskey = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.paused.subject'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.sign-in-paused');
    }

    protected function recipientKey(): ?string
    {
        return $this->pgpKey;
    }
}
