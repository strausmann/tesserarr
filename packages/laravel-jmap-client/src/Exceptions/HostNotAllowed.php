<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/**
 * A URL is not https, or its host resolves to a private, loopback or
 * link-local address (and private hosts are not allowed). Guards discovery
 * and OAuth against being turned into a probe of the internal network.
 */
final class HostNotAllowed extends JmapException
{
    public function __construct(string $reason)
    {
        parent::__construct($reason, sprintf('The address is not allowed (%s).', $reason));
    }
}
