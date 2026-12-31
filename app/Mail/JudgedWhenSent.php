<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

/**
 * A mail that is queued inside the transaction of its cause and judged by the
 * worker (OutgoingMail::queueWithin): its own send() applies
 * `mail.without_key`, and every outcome of it is in the audit log.
 */
interface JudgedWhenSent extends EncryptableMail
{
    /** @return $this */
    public function beforeCommit();

    /**
     * @param  string  $connection
     * @return $this
     */
    public function onConnection($connection);

    /**
     * @param  string  $queue
     * @return $this
     */
    public function onQueue($queue);
}
