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
 * This is the fast way, not the only one: a Reverb that does not answer must
 * not undo or hold up the change, and what a call here misses the server's own
 * check of its sockets ends (SocketSweep).
 */
final class LiveConnections
{
    /** What one closing call may take (config/broadcasting.php `options.timeout`), and so what several may take together. */
    public const BUDGET_SECONDS = 1.0;

    public function __construct(private readonly Factory $broadcasting) {}

    public function close(int $userId): bool
    {
        try {
            $broadcaster = $this->broadcasting->connection();
            if ($broadcaster instanceof PusherBroadcaster) {
                $broadcaster->getPusher()->terminateUserConnections((string) $userId);
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('The live connections of an account could not be closed; the WebSocket server ends them at its next check.', ['account' => $userId, 'exception' => $e::class]);

            return false;
        }
    }

    /**
     * The connections of several accounts (a change of a role): the request waits about as long as for one call. After
     * a failure, or when another call would not fit, the rest is left to the server's own check.
     *
     * @param  list<int>  $userIds
     */
    public function closeAll(array $userIds): void
    {
        $started = microtime(true);
        $longest = 0.0;
        foreach ($userIds as $index => $userId) {
            $begun = microtime(true);
            if ($index > 0 && $begun - $started + $longest >= self::BUDGET_SECONDS) {
                $this->leave(array_slice($userIds, $index));

                return;
            }
            if (! $this->close($userId)) {
                $this->leave(array_slice($userIds, $index + 1));

                return;
            }
            $longest = max($longest, microtime(true) - $begun);
        }
    }

    /** @param list<int> $userIds */
    private function leave(array $userIds): void
    {
        if ($userIds !== []) {
            Log::warning('The live connections of further accounts are left to the check of the WebSocket server.', ['accounts' => $userIds]);
        }
    }
}
