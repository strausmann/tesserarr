<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

use RuntimeException;

/**
 * Every failure of this package. The message names the class of the failure
 * and never repeats what a server sent: an answer of a mail server may name a
 * recipient, a token or a mail body, and a message ends up in logs and in
 * failed queue jobs. $reason is a short, stable word to show or to branch on.
 */
abstract class JmapException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, int $code = 0)
    {
        parent::__construct($message, $code);
    }
}
