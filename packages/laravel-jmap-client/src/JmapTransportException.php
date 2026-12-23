<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient;

use Strausmann\JmapClient\Exceptions\DraftNotRemoved;
use Strausmann\JmapClient\Exceptions\JmapException;
use Strausmann\JmapClient\Exceptions\SubmissionUnknown;
use Symfony\Component\Mailer\Exception\TransportException;

/**
 * A failed delivery as the mailer sees it. $reason is the stable word of the
 * JmapException; $retry says whether a queue may try the delivery again. It
 * may not when the outcome is unknown or a refused draft remains and the
 * account cannot be asked about the message: a second attempt would send it
 * twice, or add a second draft. The message is the classified message of the
 * exception, never what the server said.
 */
final class JmapTransportException extends TransportException
{
    public function __construct(string $message, int $code, public readonly string $reason, public readonly bool $retry, public readonly ?string $detail = null)
    {
        parent::__construct($message, $code);
    }

    public static function from(JmapException $failed): self
    {
        $retry = ! ($failed instanceof SubmissionUnknown || $failed instanceof DraftNotRemoved) || $failed->retrySafe;

        return new self($failed->getMessage(), $failed->getCode(), $failed->reason, $retry, $failed instanceof DraftNotRemoved ? $failed->refusal : null);
    }
}
