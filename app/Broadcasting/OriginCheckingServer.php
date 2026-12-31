<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Protocols\Pusher\Exceptions\InvalidOrigin;
use Laravel\Reverb\Protocols\Pusher\Server;

/**
 * Reverb's socket server with our origin check: the package compares the host of the Origin only, this one the
 * scheme and the port too where the allowed entry names them (AllowedOrigins). Bound over the package class
 * (AppServiceProvider), which Reverb resolves from the container when its server starts.
 */
final class OriginCheckingServer extends Server
{
    protected function verifyOrigin(Connection $connection): void
    {
        if (! AllowedOrigins::allows($connection->app()->allowedOrigins(), $connection->origin())) {
            throw new InvalidOrigin;
        }
    }
}
