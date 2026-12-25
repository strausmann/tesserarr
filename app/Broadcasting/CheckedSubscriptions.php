<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use App\Models\User;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\EventHandler;

/**
 * Reverb's event handler, with one more question before a private channel is
 * subscribed: may the account still have it (ADR-0025)?
 *
 * The signature of /broadcasting/auth has no expiry, and closing the
 * connections of an account reaches only what is subscribed already. Without
 * this check a client could hold its signature back and subscribe after the
 * account was removed, locked or lost the permission. Reverb runs one message
 * after the other: either the subscription is in place when the closing call
 * arrives, or this check already sees the change.
 *
 * The signature is checked first, so only a subscription the application
 * signed makes the server read the database. A read that fails refuses the
 * subscription.
 */
final class CheckedSubscriptions extends EventHandler
{
    public function __construct(ChannelManager $channels, private readonly ChannelAccess $access)
    {
        parent::__construct($channels);
    }

    public function subscribe(Connection $connection, string $channel, ?string $auth = null, ?string $data = null): void
    {
        foreach (['private-', 'presence-'] as $prefix) {
            if (str_starts_with($channel, $prefix) && ! $this->stillAllowed($connection, $channel, substr($channel, strlen($prefix)), $auth, $data)) {
                $this->sendSubscriptionError($connection, $channel, 'AuthError', 'Subscription refused');

                return;
            }
        }

        parent::subscribe($connection, $channel, $auth, $data);
    }

    private function stillAllowed(Connection $connection, string $channel, string $name, ?string $auth, ?string $data): bool
    {
        $signature = hash_hmac('sha256', "{$connection->id()}:{$channel}".($data === null ? '' : ":{$data}"), $connection->app()->secret());
        if ($data === null || ! hash_equals($signature, substr((string) strrchr((string) $auth, ':'), 1))) {
            return false;
        }
        $claims = json_decode($data, true);
        $id = is_array($claims) ? ($claims['user_id'] ?? null) : null;
        $user = is_string($id) && ctype_digit($id) ? User::query()->find((int) $id) : null;

        return $user instanceof User && $this->access->allows($user, $name);
    }
}
