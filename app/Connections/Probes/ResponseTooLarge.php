<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Probes;

use RuntimeException;

/**
 * A service answered with more than GuardedGet::MAX_BODY, said so or not. Callers class it as a bad answer
 * (never `connect_failed`: the connection was made), and never quote its text.
 */
final class ResponseTooLarge extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('answer too large');
    }
}
