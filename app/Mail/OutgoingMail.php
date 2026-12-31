<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Settings\Settings;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;

/**
 * The one way a mail of the application is queued, so that `mail.without_key`
 * holds for every one of them (ADR-0030): with `withhold`, a mail that would
 * go out unencrypted is not queued. tests/Feature/Mail/OutgoingMailTest.php
 * fails on a mail queued anywhere else.
 */
final class OutgoingMail
{
    /** The queue connection (and queue) for queueWithin() where the configured queue is not in this database. */
    public const OUTBOX = 'notices';

    public function __construct(private readonly Settings $settings) {}

    /** May a mail go to a recipient for whom there is no key: to this account, or to somebody without one? */
    public function allowsPlainText(?int $account = null): bool
    {
        return WithoutKeyPolicy::for($this->settings, $account) === WithoutKeyPolicy::SendPlain;
    }

    /** Queues the mail after the transaction; false when the policy or a hold on the account withholds it. */
    public function queue(string $address, ?string $locale, Mailable&EncryptableMail $mail): bool
    {
        if (! $mail->isEncrypted() && ! $this->allowsPlainText($mail->recipientAccount())) {
            return false;
        }
        Mail::to($address)->locale((string) $locale)->queue($mail->afterCommit());

        return true;
    }

    /**
     * Writes the job in the caller's transaction, so that the mail and what it
     * is about are stored together or not at all: nothing that happens after
     * the commit can lose it. Nothing is judged here (no key check inside a
     * transaction); the mail applies `mail.without_key` itself when the worker
     * sends it (JudgedWhenSent).
     */
    public function queueWithin(string $address, ?string $locale, Mailable&JudgedWhenSent $mail): void
    {
        $mail->beforeCommit();
        if (! self::queueIsInThisDatabase()) {
            $mail->onConnection(self::OUTBOX)->onQueue(self::OUTBOX);
        }
        Mail::to($address)->locale((string) $locale)->queue($mail);
    }

    /** Whether the configured queue is a table of the application's own database, so that a job joins its transaction. */
    private static function queueIsInThisDatabase(): bool
    {
        $queue = config('queue.connections.'.config('queue.default'));
        if (! is_array($queue) || ($queue['driver'] ?? null) !== 'database') {
            return false;
        }
        $database = $queue['connection'] ?? null;

        return $database === null || $database === '' || $database === config('database.default');
    }
}
