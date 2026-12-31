<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Accounts\UnseenAccounts;
use App\Audit\AuditAction;
use App\Authorization\Permission;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one place for every route with an account in its path (`{user}`), on
 * the pages and on the session API (ADR-0038): who does not see the accounts
 * gets the same 403 for an unknown one and one they may not act on. Who holds
 * `users.view` passes; the route and its controller answer as usual.
 */
final class HideUnseenAccounts
{
    /**
     * The action a refused attempt is logged under, per route that changes an
     * account. Every route with `{user}` is named here or in SHOWING: another
     * one is refused to who does not see the accounts.
     */
    private const ACTIONS = [
        'users.email' => AuditAction::EmailRequested,
        'users.email.release' => AuditAction::EmailReservationReleased,
        'users.role' => AuditAction::RoleAssigned,
        'users.lock' => AuditAction::UserLocked,
        'users.unlock' => AuditAction::UserUnlocked,
        'users.destroy' => AuditAction::UserRemoved,
        'app-api.users.factors.reset' => AuditAction::FactorReset,
    ];

    /** Routes that only show the account: they need `users.view`, so their own check refuses every id alike. */
    private const SHOWING = ['users.show', 'app-api.users.show'];

    public function __construct(private readonly UnseenAccounts $accounts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        $id = $request->route()?->parameter('user');
        if (! $actor instanceof User || $id === null || $actor->can(Permission::UsersView->value)) {
            return $next($request);
        }

        $name = (string) $request->route()->getName();
        if (in_array($name, self::SHOWING, true)) {
            return $next($request);
        }
        $action = self::ACTIONS[$name] ?? null;
        // Without `users.manage` the route's own permission check refuses every id alike.
        if ($action !== null && ! $actor->can(Permission::UsersManage->value)) {
            return $next($request);
        }
        // What is no id is taken for an unknown one.
        $id = is_string($id) && ctype_digit($id) && strlen($id) < 19 ? (int) $id : 0;
        $needed = $name === 'app-api.users.factors.reset' ? [Permission::UsersManage, Permission::InvitationsCreate] : [Permission::UsersManage];

        // A route that is named nowhere is refused: nothing is known about what it needs.
        if ($action === null || $this->accounts->find($actor, $id, $needed, $action) === null) {
            throw new AuthorizationException;
        }

        return $next($request);
    }
}
