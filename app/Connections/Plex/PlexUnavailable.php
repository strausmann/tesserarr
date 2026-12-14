<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Plex;

use RuntimeException;

/**
 * A Plex server could not be read (task 19). `errorClass` is a class of
 * ProbeResult::ERROR_CLASSES; the message never carries what the server said.
 */
final class PlexUnavailable extends RuntimeException
{
    public function __construct(public readonly string $errorClass)
    {
        parent::__construct('The Plex server could not be read ('.$errorClass.').');
    }
}
