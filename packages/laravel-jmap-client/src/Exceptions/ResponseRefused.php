<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/** An answer was not read: it was larger than the client accepts, or encoded (compressed). */
final class ResponseRefused extends JmapException
{
    public function __construct(string $reason)
    {
        parent::__construct($reason, sprintf('The server sent an answer this client does not read (%s).', $reason));
    }
}
