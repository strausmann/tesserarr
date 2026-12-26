<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\EventHandler;
use Throwable;
use WeakMap;

/**
 * Reverb's event handler, which subscribes only what this application signed
 * for an account that may have it now (ADR-0025). Every subscription of a
 * client passes here; nothing else adds a socket to a channel.
 *
 * - Only the private channels of routes/channels.php (ChannelAccess). Reverb
 *   would accept any other name (public, presence, encrypted or cache
 *   channel) with any `channel_data` the client likes, and closing the
 *   connections of an account reads the first `user_id` a socket carries: one
 *   unsigned subscription naming somebody else would hide the socket from it.
 * - One socket belongs to one account, for the same reason: with signatures of
 *   two accounts, closing the second would not find it.
 * - The signature of /broadcasting/auth has no expiry, and closing reaches only
 *   what is subscribed already, so the account is asked again here. Reverb runs
 *   one message after the other: either the subscription is in place when the
 *   closing call arrives, or this check already sees the change.
 *
 * The signature is checked first, so only a subscription the application
 * signed makes the server read the database. A read that fails or hangs
 * (LiveDatabase) refuses the subscription.
 */
final class CheckedSubscriptions extends EventHandler
{
    /** @var WeakMap<Connection, string> the account a socket belongs to, gone with the socket */
    private WeakMap $accounts;

    public function __construct(ChannelManager $channels, private readonly ChannelAccess $access, private readonly LiveDatabase $database)
    {
        parent::__construct($channels);
        $this->accounts = new WeakMap;
    }

    public function subscribe(Connection $connection, string $channel, ?string $auth = null, ?string $data = null): void
    {
        $account = str_starts_with($channel, 'private-')
            ? $this->allowedAccount($connection, $channel, substr($channel, strlen('private-')), $auth, $data)
            : null;

        if ($account === null || ($this->accounts[$connection] ?? $account) !== $account) {
            $this->sendSubscriptionError($connection, $channel, 'AuthError', 'Subscription refused');

            return;
        }
        // Meant to stay: the map is keyed by the connection, not by a request, and drops the entry with the socket.
        $this->accounts[$connection] = $account; // @phpstan-ignore tesserarr.worker.singletonState (state of a socket, not of a request)

        parent::subscribe($connection, $channel, $auth, $data);
    }

    /** The id of the account the signed subscription is for, or null when it gets no subscription. */
    private function allowedAccount(Connection $connection, string $channel, string $name, ?string $auth, ?string $data): ?string
    {
        $signature = hash_hmac('sha256', "{$connection->id()}:{$channel}:{$data}", $connection->app()->secret());
        if ($data === null || $data === '' || ! hash_equals($signature, substr((string) strrchr((string) $auth, ':'), 1))) {
            return null;
        }
        $claims = json_decode($data, true);
        $id = is_array($claims) ? ($claims['user_id'] ?? null) : null;
        if (! is_string($id) || ! ctype_digit($id)) {
            return null;
        }

        try {
            return $this->database->read(function () use ($id, $claims, $name): ?string {
                $user = User::query()->find((int) $id);

                // A signature from before the account's sessions were ended (a newer sign-in epoch) opens nothing.
                return $user instanceof User && ($claims['epoch'] ?? null) === $user->sign_in_epoch && $this->access->allows($user, $name) ? (string) $user->getKey() : null;
            });
        } catch (Throwable $e) {
            Log::warning('A subscription could not be checked against the database.', ['exception' => $e::class]);

            return null;
        }
    }
}
