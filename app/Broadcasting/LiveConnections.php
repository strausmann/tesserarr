<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Closes the open WebSocket connections of an account (ADR-0025). Reverb
 * knows whose a connection is from the `user_id` the channel authorisation
 * carries (App\Http\Middleware\NameLiveConnection). A closed page reconnects
 * and asks for its channels again, which is refused for an account that may
 * no longer have them.
 *
 * Best effort: a Reverb that does not answer must not undo or hold up the
 * change. The connection carries only ids and states, and every page reload
 * is authorised again.
 */
final class LiveConnections
{
    public function __construct(private readonly Factory $broadcasting) {}

    public function close(int $userId): void
    {
        try {
            $broadcaster = $this->broadcasting->connection();
            if ($broadcaster instanceof PusherBroadcaster) {
                $broadcaster->getPusher()->terminateUserConnections((string) $userId);
            }
        } catch (Throwable $e) {
            Log::warning('The live connections of an account could not be closed.', ['exception' => $e::class]);
        }
    }
}
