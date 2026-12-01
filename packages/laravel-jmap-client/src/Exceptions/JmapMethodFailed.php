<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/**
 * A method call was refused (RFC 8620 §3.6.2) or an object was not created
 * (SetError, §5.3). $type is the error type of the specification; the
 * description the server may add is dropped.
 */
class JmapMethodFailed extends JmapException
{
    public function __construct(public readonly string $type, string $method)
    {
        parent::__construct(self::classify($type), sprintf('The JMAP method %s failed with the error type %s.', $method, $type));
    }

    private static function classify(string $type): string
    {
        return preg_match('/\\A[A-Za-z]{1,40}\\z/', $type) === 1 ? $type : 'unknown';
    }
}
