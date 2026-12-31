<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Transport\SmtpAnswerTooLarge;
use App\Mail\Transport\SmtpTooSlow;
use RuntimeException;
use Strausmann\JmapClient\JmapTransportException;
use Throwable;

/**
 * A mail could not be delivered. It replaces the exception of the transport
 * before the queue sees it (TranslatesDeliveryFailures): failed_jobs keeps
 * the job's payload encrypted (ShouldBeEncrypted), but the column
 * `exception` in plain text, and an SMTP answer such as "550 <address>
 * rejected" carries the recipient. This exception names the class of the
 * failure and its code, nothing of the message, and has no previous
 * exception (its text would be written as well).
 *
 * $reason is the stable word of a JMAP failure (submission_unknown,
 * draft_not_removed, http_502, …), null for any other. $retry says whether the
 * queue may try the delivery again (FailWithoutRetry): not when the mail may
 * have gone out and the account cannot be asked, or a refused draft remains.
 */
final class MailDeliveryFailed extends RuntimeException
{
    public function __construct(public readonly string $failure, int $code = 0, public readonly bool $retry = true, public readonly ?string $reason = null)
    {
        parent::__construct(sprintf('Mail delivery failed (%s, code %d); the transport message is withheld because it may name the recipient.', $failure, $code), $code);
    }

    public static function from(Throwable $e): self
    {
        if ($e instanceof JmapTransportException) {
            // The reason of a refusal that left its draft behind is part of it: the operator sees both.
            return new self($e::class.':'.$e->reason.($e->detail !== null ? ':'.$e->detail : ''), (int) $e->getCode(), $e->retry, $e->reason);
        }

        if ($e instanceof SmtpTooSlow || $e instanceof SmtpAnswerTooLarge) {
            // In the message too: failed_jobs keeps text, and the self-test reads the reason from it.
            return new self($e::class.':'.$e::REASON, (int) $e->getCode(), reason: $e::REASON);
        }

        return new self($e::class, (int) $e->getCode());
    }
}
