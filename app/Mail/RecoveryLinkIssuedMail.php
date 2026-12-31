<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SentMessage;
use Illuminate\Queue\SerializesModels;
use SensitiveParameter;
use Throwable;

/**
 * Tells the holder of an account that a recovery link was issued for it
 * (ADR-0030). It carries no link, so whoever reads it gains nothing. Queued
 * encrypted, PGP when the account has a key.
 *
 * Its job is written in the transaction of the link (OutgoingMail::queueWithin)
 * and every outcome is in the audit log: sent, withheld with the reason (no key
 * and `withhold`, a hold on the account, a key that no longer encrypts), or
 * given up with the reason. Never an address.
 */
final class RecoveryLinkIssuedMail extends Mailable implements JudgedWhenSent, ShouldBeEncrypted, ShouldQueue
{
    use ComposesAppMail, Queueable, SerializesModels, TranslatesDeliveryFailures {
        TranslatesDeliveryFailures::send as private deliver;
    }

    public function __construct(
        public readonly string $username,
        public readonly string $instance,
        #[SensitiveParameter] public readonly ?string $pgpKey = null,
    ) {}

    /** @param  MailFactory|Mailer  $mailer */
    public function send($mailer): ?SentMessage
    {
        if ($this->pgpKey === null && ! app(OutgoingMail::class)->allowsPlainText($this->accountId)) {
            $held = $this->accountId !== null && WithoutKeyPolicy::heldBack($this->accountId);
            $this->record(AuditAction::MailWithheldNoKey, ['kind' => 'recovery_notice', 'reason' => $held ? 'held' : 'withhold']);

            return null;
        }

        $sent = $this->deliver($mailer);
        if ($sent !== null) {
            // It is out: a failure to write the entry must not send it again.
            rescue(fn () => $this->record(AuditAction::RecoveryNoticeSent, [], AuditOutcome::Done));
        }

        return $sent;
    }

    /** Called by the queue when it gives the mail up (SendQueuedMailable::failed). */
    public function failed(Throwable $failure): void
    {
        $reason = MailFailureReason::of($failure);
        // `key_check` is a check that never ended: it says nothing about the key.
        if ($reason !== 'key_check' && str_starts_with($reason, 'key_')) {
            $this->record(AuditAction::MailWithheldNoKey, ['kind' => 'recovery_notice', 'reason' => substr($reason, 4)]);

            return;
        }
        $this->record(AuditAction::RecoveryNoticeFailed, ['reason' => $reason]);
    }

    /** @param  array<string, string>  $context */
    private function record(AuditAction $action, array $context, AuditOutcome $outcome = AuditOutcome::Denied): void
    {
        $account = $this->accountId === null ? null : User::query()->find($this->accountId);
        if ($account !== null) {
            app(AuditLogger::class)->record($action, Actor::cli('worker'), $account, $context, $outcome);
        }
    }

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
