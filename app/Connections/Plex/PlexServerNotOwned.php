<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Plex;

/**
 * plex.tv lists the server at the address, but another account owns it and shares it with the account that signed in:
 * the addresses of such a server are kept by its owner, not by the person who signs in. Only the servers the account
 * itself owns are taken. Nothing is stored.
 */
final class PlexServerNotOwned extends PlexServerNotInAccount
{
    public function __construct()
    {
        parent::__construct();
        $this->message = 'The server at this address is shared with the account by another account; only servers the account owns are taken.';
    }
}
