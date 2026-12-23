<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient;

/**
 * What a sender remembers about the messages it sends, so that a second attempt
 * for the same message can tell itself from the first. The first attempt sends
 * at once: nothing can be there twice yet. Only an attempt that follows one
 * that began looks for the message first (JmapClient::sendMessage), because
 * that earlier attempt may have sent it and lost the answer.
 *
 * The record must outlive the process (a worker that is stopped after the
 * request went out, a queue that is retried by hand): a database or a cache,
 * not a property. It holds the Message-ID and a number, never an address or a
 * link.
 */
interface SendLedger
{
    /**
     * Records that a send of this message begins, and answers how many sends of
     * it had begun before this one: 0 for the first attempt.
     */
    public function begin(string $messageId): int;

    /** Unix time the message was queued (the first attempt began at the earliest then), or null when the ledger does not know. */
    public function queuedAt(string $rfc5322): ?int;
}
