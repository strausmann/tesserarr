<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Plex;

use RuntimeException;

/**
 * The server behind the connection's address is not one of the servers of the Plex account that signed in (task 19):
 * a foreign host, or an address that does not answer as a Plex server. Nothing is stored.
 */
final class PlexServerNotInAccount extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The server at this address is not a server of that Plex account.');
    }
}
