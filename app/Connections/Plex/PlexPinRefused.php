<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Plex;

use RuntimeException;

/** The PIN of a Plex sign-in is not one of this browser, not for this connection, used up or run out (task 19). */
final class PlexPinRefused extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('There is no open Plex sign-in for this connection in this session.');
    }
}
