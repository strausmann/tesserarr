<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/**
 * The authorization server refused a request. $error is the error code of
 * RFC 6749 §5.2 or RFC 8628 §3.5; error_description is dropped.
 */
class OAuthFailed extends JmapException
{
    /** The error code; "unknown" where the server sent anything but such a code. */
    public readonly string $error;

    public function __construct(string $error, string $step)
    {
        $this->error = preg_match('/\\A[a-z0-9_]{1,40}\\z/', $error) === 1 ? $error : 'unknown';
        parent::__construct($this->error, sprintf('The authorization server refused %s (%s).', $step, $this->error));
    }
}
