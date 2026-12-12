<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/** An answer did not have the shape the specification describes. */
final class JmapProtocolError extends JmapException
{
    public function __construct(string $reason)
    {
        parent::__construct($reason, sprintf('The JMAP server sent an answer this client cannot use (%s).', $reason));
    }
}
