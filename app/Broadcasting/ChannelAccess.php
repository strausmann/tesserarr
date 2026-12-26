<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use App\Authorization\Authorizer;
use App\Authorization\Permission;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/**
 * Who may have which private channel of routes/channels.php, as of now. The
 * HTTP authorisation asks through the gate, with the session of the request;
 * the WebSocket server asks this class again when the channel is subscribed
 * (CheckedSubscriptions) and while it stays subscribed (SocketSweep), where
 * there is no session.
 */
final class ChannelAccess
{
    /** Channel => the permission it needs. */
    public const PERMISSIONS = [
        'status' => Permission::StatusView,
        'satellites' => Permission::SatellitesManage,
    ];

    /** The channel of one account. */
    public const ACCOUNT = 'App.Models.User.';

    public function __construct(private readonly Authorizer $authorizer) {}

    /** $channel without its "private-" prefix. An unknown channel is nobody's. */
    public function allows(User $user, string $channel): bool
    {
        if (isset(self::PERMISSIONS[$channel])) {
            return $this->authorizer->holds($user, self::PERMISSIONS[$channel]);
        }

        return $channel === self::ACCOUNT.$user->getKey() && ! $user->isBlocked();
    }

    /**
     * allows() for many accounts at once, as they were just read: one query for all their permissions.
     *
     * @param  Collection<int, User>  $users
     * @return Closure(User, string): bool
     */
    public function among(Collection $users): Closure
    {
        $granted = User::grantedPermissionsOfAll($users->modelKeys());

        return fn (User $user, string $channel): bool => $user->locked_at === null && (isset(self::PERMISSIONS[$channel])
            ? in_array(self::PERMISSIONS[$channel], $granted[$user->id] ?? [], true)
            : $channel === self::ACCOUNT.$user->id);
    }
}
