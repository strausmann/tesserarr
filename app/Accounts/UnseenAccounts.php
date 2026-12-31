<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Accounts;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Authorization\Permission;
use App\Authorization\PrivilegeEscalation;
use App\Authorization\RoleGuard;
use App\Models\User;

/**
 * Which account an actor without `users.view` may name by its id (ADR-0038).
 * Ids are sequential, so an unknown account and one the actor may not act on
 * have to look alike: in the answer (the caller's part) and in the work done
 * to find out, which is why both take the same queries and leave the same
 * entry in the log.
 */
final class UnseenAccounts
{
    public function __construct(
        private readonly RoleGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The account $id when $actor holds every one of $needed and every
     * permission of the account; null otherwise, the attempt logged as
     * refused under $action.
     *
     * @param  list<Permission>  $needed
     * @param  array<string, mixed>  $context
     */
    public function find(User $actor, int $id, array $needed, AuditAction $action, array $context = []): ?User
    {
        $by = Actor::user($actor);
        try {
            // First what the actor may do at all: without it no account is looked up.
            $this->guard->assertCanGrant($by, $needed);
            $account = User::query()->find($id);
            // An unknown id is checked like an account without a permission.
            $this->guard->assertReaches($by, $account ?? (new User)->forceFill(['id' => $id]));
            if ($account !== null) {
                return $account;
            }
        } catch (PrivilegeEscalation) {
            // Refused like an unknown account.
        }
        $this->audit->record($action, $by, null, [...$context, 'account' => $id], AuditOutcome::Denied);

        return null;
    }
}
