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
use Illuminate\Support\Facades\DB;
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

    /** The row of the link (email_confirmations), to note there when the mail does not go out. */
    public ?int $confirmationId = null;

    public function forConfirmation(int $confirmationId): static
    {
        $this->confirmationId = $confirmationId;

        return $this;
    }

    protected function dropped(string $reason): void
    {
        $this->noteUndelivered(mb_substr($reason, 0, 64));
    }

    protected function delivered(): void
    {
        $this->noteUndelivered(null);
    }

    private function noteUndelivered(?string $reason): void
    {
        if ($this->confirmationId !== null) {
            DB::table('email_confirmations')->where('id', $this->confirmationId)->update(['undelivered' => $reason]);
        }
    }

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
