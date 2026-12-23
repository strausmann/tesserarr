<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/**
 * The request that submits a message was sent, and no definite answer came
 * back (timeout, dropped connection, a 5xx of a gateway in front of the
 * server, an answer that is not a method response). The server may have sent
 * the message: nobody knows.
 *
 * $retrySafe says whether a second attempt may go on: it is true when the
 * client could ask the account for the message by its Message-ID (the next
 * attempt does, and then sends nothing a second time), false when the server
 * cannot be asked. A retry that cannot be checked would send the mail twice.
 */
final class SubmissionUnknown extends JmapException
{
    public function __construct(public readonly bool $retrySafe, string $step)
    {
        parent::__construct('submission_unknown', sprintf('The JMAP server gave no definite answer to %s; the message may or may not have been sent.', $step));
    }
}
