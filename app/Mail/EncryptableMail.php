<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Throwable;

/** A mail of the application: it knows whether it goes out encrypted (ComposesAppMail). */
interface EncryptableMail
{
    public function isEncrypted(): bool;

    /** The entry for an account whose mail is not queued at all (RecordsMailOutcome). */
    public function withheldBeforeQueue(): void;

    /** The entry for a waiting mail that is taken out of the queue (RecordsMailOutcome). */
    public function withdrawn(string $reason): void;

    /** The entry and the follow-up for a mail that is given up (RecordsMailOutcome). */
    public function failed(Throwable $failure): void;

    /** Why the mail is for nobody any more (account removed, link taken back), or null while it holds. */
    public function noLongerHolds(): ?string;

    /** The account the mail is for, or null (an invitee has none). */
    public function recipientAccount(): ?int;

    /**
     * Queued after the transaction, or with it (Queueable).
     *
     * @return $this
     */
    public function beforeCommit();

    /**
     * Queued after the transaction (Queueable).
     *
     * @return $this
     */
    public function afterCommit();
}
