<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/**
 * The refresh token is gone or was refused (`invalid_grant`): the account
 * has to be signed in again. Never retried: with rotating refresh tokens a
 * replayed old token revokes the whole grant.
 */
final class ReauthRequired extends OAuthFailed
{
    public function __construct()
    {
        parent::__construct('invalid_grant', 'the refresh token');
    }
}
