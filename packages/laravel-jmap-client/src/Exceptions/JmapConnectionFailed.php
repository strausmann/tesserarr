<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/** The server could not be reached, or did not answer within the timeout. */
final class JmapConnectionFailed extends JmapException
{
    public function __construct(string $step)
    {
        parent::__construct('connection', sprintf('The JMAP server could not be reached or did not answer in time (%s).', $step));
    }
}
