<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/** The user code of a device sign-in expired before it was confirmed. */
final class DeviceCodeExpired extends OAuthFailed
{
    public function __construct()
    {
        parent::__construct('expired_token', 'the device sign-in');
    }
}
