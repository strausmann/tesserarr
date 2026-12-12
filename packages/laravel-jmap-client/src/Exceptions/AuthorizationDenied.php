<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/** The person signing in declined the request. */
final class AuthorizationDenied extends OAuthFailed
{
    public function __construct()
    {
        parent::__construct('access_denied', 'the sign-in');
    }
}
