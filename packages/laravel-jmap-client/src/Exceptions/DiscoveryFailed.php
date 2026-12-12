<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/** No JMAP session could be found for an address or a URL. */
final class DiscoveryFailed extends JmapException
{
    public function __construct(string $reason)
    {
        parent::__construct($reason, sprintf('No JMAP session was found (%s).', $reason));
    }
}
