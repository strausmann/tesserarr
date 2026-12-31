<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Tokens;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Authorization\Permission;
use App\Authorization\PrivilegeEscalation;
use App\Authorization\RoleGuard;
use App\Invitations\OpenLinks;
use App\Mfa\LiveSession;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Revokes an API token: the row is deleted, so the next request with it is
 * refused (Sanctum finds no token), and the revocation is logged in the same
 * transaction. Who may revoke which token is decided before, by the caller,
 * through the Authorizer (`tokens.manage_own` for the own, `tokens.manage_all`
 * for any). Whether the invitations made with it may be revoked along with it
 * is decided here (ADR-0030).
 */
final class TokenRevoker
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ConnectionInterface $db,
        private readonly OpenLinks $links,
        private readonly RoleGuard $guard,
    ) {}

    /**
     * @param  bool  $withInvitations  also revoke the open invitation links issued with it (ADR-0030): own ones
     *                                 always, another account's only with `invitations.revoke`; the console may
     *
     * @throws ModelNotFoundException when the token is already gone
     * @throws PrivilegeEscalation when $by may not revoke those invitations; nothing is changed
     */
    public function revoke(PersonalAccessToken $token, Actor $by, bool $withInvitations = false): void
    {
        $owner = (int) $token->getAttribute('tokenable_id');

        try {
            $this->db->transaction(function () use ($token, $by, $owner, $withInvitations): void {
                if ($withInvitations) {
                    $open = $this->links->issuedByToken((int) $token->getKey(), $owner);
                    // The links before the accounts (ADR-0025).
                    $this->links->hold($open);
                    $this->assertMayRevokeInvitations($by, $owner);
                } else {
                    // The account row and the sign-in of who revokes (ADR-0030); above, lockAccounts() does it.
                    LiveSession::lockActor();
                }
                /** @var PersonalAccessToken|null $locked */
                $locked = PersonalAccessToken::query()->whereKey($token->getKey())->lockForUpdate()->first();
                if ($locked === null) {
                    throw (new ModelNotFoundException)->setModel(PersonalAccessToken::class, [$token->getKey()]);
                }
                // After the lock on the access: an invitation it was issuing is committed by now, and read here.
                if ($withInvitations) {
                    $this->links->revoke($this->links->issuedByToken((int) $token->getKey(), $owner), $by, 'token_revoked');
                }

                $locked->delete();
                $this->audit->record(AuditAction::TokenRevoked, $by, $locked, [
                    'label' => (string) $locked->getAttribute('name'),
                    'owner' => $owner,
                ]);
            }, 3);
        } catch (PrivilegeEscalation $refused) {
            $this->audit->record(AuditAction::TokenRevoked, $by, $token, [
                'label' => (string) $token->getAttribute('name'),
                'owner' => $owner,
            ], AuditOutcome::Denied);

            throw $refused;
        }
    }

    /** May $by revoke the invitations of a token of the account $owner? Also what the token page shows the box by. */
    public function mayRevokeInvitations(Actor $by, int $owner): bool
    {
        if ($by->type === Actor::CLI) {
            return true;
        }
        if ($by->user === null || $by->user->isBlocked()) {
            return false;
        }

        return (int) $by->user->getKey() === $owner || in_array(Permission::InvitationsRevoke, $this->guard->grantableBy($by), true);
    }

    /** @throws PrivilegeEscalation */
    private function assertMayRevokeInvitations(Actor $by, int $owner): void
    {
        // Under the row of the actor: a demotion or lock waits, or is read.
        $this->guard->lockAccounts([], [$by->user]);
        $by->user?->refresh();
        if (! $this->mayRevokeInvitations($by, $owner)) {
            throw new PrivilegeEscalation([Permission::InvitationsRevoke]);
        }
    }
}
