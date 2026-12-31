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
use Illuminate\Support\Str;
use Throwable;

/**
 * The one place where the end of a mail to an account is written to the audit
 * log (ADR-0039), used by every mailable through ComposesAppMail: sent,
 * withheld with the reason, or given up with the reason. The kind of the mail
 * is its class name; never an address or a link.
 */
trait RecordsMailOutcome
{
    /** Called by the queue when it gives the mail up (SendQueuedMailable::failed). */
    public function failed(Throwable $failure): void
    {
        // Given up after its account was removed: the mail was for nobody any more.
        if ($this->accountRemoved()) {
            $this->withdrawn('account_removed');

            return;
        }
        $reason = MailFailureReason::of($failure);
        if ($this->accountId !== null) {
            // `key_check` is a check that never ended: it says nothing about the key.
            if ($reason !== 'key_check' && str_starts_with($reason, 'key_')) {
                $this->recordOutcome(AuditAction::MailWithheldNoKey, ['reason' => substr($reason, 4), 'when' => 'sending']);
            } else {
                $this->recordOutcome(AuditAction::AccountMailFailed, ['reason' => $reason]);
            }
        }
        $this->dropped($reason);
    }

    /** The mail is not queued at all: `mail.without_key` or a hold on the account (OutgoingMail::queue). */
    public function withheldBeforeQueue(): void
    {
        if ($this->accountId !== null) {
            $this->recordOutcome(AuditAction::MailWithheldNoKey, ['reason' => $this->noKeyReason()]);
        }
    }

    /**
     * Whether the account this mail is for is gone. The shared lock waits for a removal that is being committed.
     *
     * @phpstan-impure the account may be removed while the mail is being worked on
     */
    protected function accountRemoved(): bool
    {
        return $this->accountId !== null && User::query()->whereKey($this->accountId)->sharedLock()->value('id') === null;
    }

    /** It is not sent: taken out of the queue while it waited (MailQueuePurge), or stopped by the worker. */
    public function withdrawn(string $reason): void
    {
        if ($this->accountId !== null) {
            $this->recordOutcome(AuditAction::AccountMailWithdrawn, ['reason' => $reason]);
        }
    }

    /** It is out: a failure to write anything about it must not send it again. */
    private function recordSent(): void
    {
        if ($this->accountId !== null) {
            // Also after queue:retry: what an earlier attempt noted on the account no longer holds.
            rescue(fn () => $this->delivered());
            rescue(fn () => $this->recordOutcome(AuditAction::AccountMailSent, [], AuditOutcome::Done));
        }
    }

    private function noKeyReason(): string
    {
        return $this->accountId !== null && WithoutKeyPolicy::heldBack($this->accountId) ? 'held' : 'withhold';
    }

    /** @param  array<string, string>  $context */
    private function recordOutcome(AuditAction $action, array $context, AuditOutcome $outcome = AuditOutcome::Denied): void
    {
        // A removed account is still named by its number (its waiting mail is withdrawn with the removal).
        $account = $this->accountId === null ? null : User::query()->find($this->accountId) ?? (new User)->forceFill(['id' => $this->accountId]);
        $kind = Str::snake(Str::beforeLast(class_basename($this), 'Mail'));
        app(AuditLogger::class)->record($action, Actor::console(), $account, ['kind' => $kind, ...$context], $outcome);
    }

    /** A mail that somebody waits for says more about not arriving (an invitation, the confirmation link). */
    protected function dropped(string $reason): void {}

    protected function delivered(): void {}
}
