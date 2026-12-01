<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/** The server answered a request with an HTTP error status. */
final class JmapRequestFailed extends JmapException
{
    public function __construct(public readonly int $status, string $step)
    {
        parent::__construct("http_{$status}", sprintf('The JMAP server answered %s with HTTP %d.', $step, $status), $status);
    }
}
