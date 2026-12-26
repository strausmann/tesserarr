<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Accounts;

use App\Audit\Actor;
use App\Authorization\PrivilegeEscalation;
use App\Authorization\RoleGuard;
use App\Authorization\Roles;
use App\Invitations\InvitationService;
use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * What the server would refuse an actor with `users.manage` on the page of an account (issue #284), so that the page
 * offers only what works. The answers come from the checks the actions themselves run (RoleGuard::assertReaches and
 * assertMayGive, InvitationService::assertMayRecover, RoleGuard::isOnlyActiveOperator). The actions still check:
 * this is what the page shows, not what lets anybody in.
 *
 * Each action is null when it is allowed, or says why not: `self`, `permissions` (the account holds one the actor
 * lacks), `last_operator`, `invitations` (no recovery invitation may be issued).
 */
final class AccountActions
{
    public const SELF = 'self';

    public const PERMISSIONS = 'permissions';

    public const LAST_OPERATOR = 'last_operator';

    public const INVITATIONS = 'invitations';

    public function __construct(
        private readonly RoleGuard $guard,
        private readonly InvitationService $invitations,
    ) {}

    /**
     * @return array{role: string|null, roles: list<string>, email: string|null, lock: string|null, remove: string|null, recover: string|null, reset: string|null}
     */
    public function of(User $actor, User $target): array
    {
        $by = Actor::user($actor);
        $self = $actor->getKey() === $target->getKey();
        $reach = $this->refusal(fn () => $this->guard->assertReaches($by, $target)) ? self::PERMISSIONS : null;
        $last = $this->guard->isOnlyActiveOperator($target) ? self::LAST_OPERATOR : null;
        $recover = $reach ?? ($this->refusal(fn () => $this->invitations->assertMayRecover($by, $target)) ? self::INVITATIONS : null);

        $roles = Role::query()->where('guard_name', Roles::GUARD)->orderBy('id')->get()
            ->filter(fn (Role $role) => ! $this->refusal(fn () => $this->guard->assertMayGive($by, $role)))
            ->map(fn (Role $role) => (string) $role->getAttribute('name'));

        return [
            'role' => $reach ?? $last,
            // The roles it can be given; the one it has stays in the list, it is what the choice shows.
            'roles' => array_values($roles->merge($target->getRoleNames())->unique()->all()),
            'email' => $reach,
            'lock' => $self ? self::SELF : ($reach ?? $last),
            'remove' => $self ? self::SELF : ($reach ?? $last),
            'recover' => $self ? self::SELF : $recover,
            'reset' => $self ? self::SELF : $recover,
        ];
    }

    /** @param  callable(): void  $check */
    private function refusal(callable $check): bool
    {
        try {
            $check();
        } catch (PrivilegeEscalation) {
            return true;
        }

        return false;
    }
}
