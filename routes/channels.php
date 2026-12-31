<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Broadcasting\ChannelAccess;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

// Loaded by App\Runtime\RoleBoot after Broadcast::routes(). The account's own
// channel is self-service, no permission
// (tests/Feature/Security/AuthorizerCallersTest.php). A channel that needs a
// permission asks the Authorizer through the gate of that permission, like
// every route (ADR-0016); the callback is only reached for a signed-in account
// of the session, so a token on /broadcasting/auth never gets this far
// (tests/Feature/Broadcasting/ChannelAuthTest.php). All channels are private.
// A guest reaches a callback when the channel name carries no private- prefix: refuse, never fail.
Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return $user !== null && (string) $user->id === (string) $id;
});

// The status page: the state of the connections (task 22).
Broadcast::channel('status', static fn (?User $user): bool => $user !== null && Gate::forUser($user)->allows(ChannelAccess::PERMISSIONS['status']->value));

// The satellites page: their state and their jobs (task 22).
Broadcast::channel('satellites', static fn (?User $user): bool => $user !== null && Gate::forUser($user)->allows(ChannelAccess::PERMISSIONS['satellites']->value));
