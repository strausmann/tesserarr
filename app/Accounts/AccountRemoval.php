<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Accounts;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Authorization\LastOperatorProtected;
use App\Authorization\Permission;
use App\Authorization\PrivilegeEscalation;
use App\Authorization\RoleGuard;
use App\Broadcasting\LiveConnections;
use App\Invitations\Invitation;
use App\Mail\MailQueuePurge;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Removes an account for good (issue #284, ADR-0025). The row of the account
 * is deleted, not anonymised; the log keeps its entries and names the account
 * by the username the removal entry carries (AuditPresenter).
 *
 * What goes with the account, in one transaction: its sessions and API tokens
 * (no foreign key), its role, its sign-in methods, recovery codes, address
 * claims, individual grants and visits (foreign keys), the recovery
 * invitations for it, every queued or failed mail for it or to one of its
 * addresses (MailQueuePurge). Open invitations it issued are revoked, each
 * with an entry; the invitation the account came from keeps its row without
 * note, address of origin and reservation. Default grants and the things the
 * account set up (connections, shares, mail account) stay; a "created by"
 * that named it is emptied by the database.
 *
 * Refused: the own account, the last active operator, an account that holds a
 * permission the actor lacks (RoleGuard), and an actor who lost the right to
 * remove since the request was authorised.
 *
 * Lock order (ADR-0025): the invitation rows the removal changes, then the
 * accounts in id order (RoleGuard::lockAccounts), then the role rows. That is
 * the order of a redemption (invitation, then accounts), so the two never wait
 * in a circle. The login-method guard is not taken: a removal takes no way to
 * sign in from any account that stays.
 */
final class AccountRemoval
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly RoleGuard $guard,
        private readonly AuditLogger $audit,
        private readonly MailQueuePurge $mail,
        private readonly LiveConnections $live,
    ) {}

    /**
     * What the removal takes with it, for the question before it.
     *
     * @return array{invitations: int, grants: int, passkeys: int, api_accesses: int}
     */
    public function preview(User $user): array
    {
        return [
            'invitations' => $this->openIssuedBy((int) $user->getKey())->count(),
            'grants' => $this->db->table('grants')->where('user_id', $user->getKey())->count(),
            'passkeys' => $this->db->table('passkeys')->where('user_id', $user->getKey())->count(),
            'api_accesses' => $this->db->table('personal_access_tokens')
                ->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->getKey())->count(),
        ];
    }

    /**
     * @throws CannotRemoveSelf
     * @throws PrivilegeEscalation
     * @throws LastOperatorProtected
     * @throws ModelNotFoundException when the account is gone already
     */
    public function remove(User $target, User $actor): void
    {
        $by = Actor::user($actor);
        $id = (int) $target->getKey();
        if ($id === (int) $actor->getKey()) {
            throw new CannotRemoveSelf;
        }

        try {
            $this->db->transaction(function () use ($target, $actor, $by, $id): void {
                $this->lockInvitations($id);
                $this->guard->lockAccounts([$target], [$actor]);

                /** @var User $account the row as it is now, under its lock */
                $account = User::query()->findOrFail($id);
                $now = User::query()->find((int) $actor->getKey());
                // Its role rows too, before they are read: a change of the role that runs now is waited for.
                if ($now !== null) {
                    $this->guard->lockPermissionsOf($now);
                }
                if ($now === null || $now->locked_at !== null || ! in_array(Permission::UsersManage, $now->grantedPermissions(), true)) {
                    throw new PrivilegeEscalation([Permission::UsersManage]);
                }
                $this->guard->lockPermissionsOf($account);
                // Nobody removes an account that can do more than they can.
                $this->guard->assertCanGrant($by, $account->grantedPermissions());

                $revoked = $this->revokeIssued($id, $by);
                $this->forgetOrigin($id);
                $counts = $this->preview($account);
                $addresses = $this->addressesOf($account);
                $username = $account->username;

                $this->guard->assertKeepsAnOperator(function () use ($account): void {
                    $this->db->table('sessions')->where('user_id', $account->getKey())->delete();
                    $account->tokens()->delete();
                    $account->delete();
                });
                $this->mail->forget($id, $addresses);

                $this->audit->record(AuditAction::UserRemoved, $by, $account, [
                    'user' => $username,
                    'invitations_revoked' => $revoked,
                    'grants' => $counts['grants'],
                    'passkeys' => $counts['passkeys'],
                    'api_accesses' => $counts['api_accesses'],
                ]);
            }, 3);
        } catch (PrivilegeEscalation $e) {
            $this->audit->record(AuditAction::UserRemoved, $by, $target, ['user' => $target->username, 'refused' => Permission::values($e->permissions)], AuditOutcome::Denied);

            throw $e;
        } catch (LastOperatorProtected $e) {
            $this->audit->record(AuditAction::UserRemoved, $by, $target, ['user' => $target->username], AuditOutcome::Denied);

            throw $e;
        }

        $this->live->close($id);
    }

    /**
     * The invitation rows the removal changes, locked before the accounts: a
     * redemption holds its invitation row first and the accounts second.
     */
    private function lockInvitations(int $id): void
    {
        Invitation::query()
            ->where(fn (Builder $any) => $any
                ->where('for_user_id', $id)
                ->orWhere('redeemed_by_user_id', $id)
                ->orWhere('reserved_user_id', $id)
                ->orWhereIn('id', $this->openIssuedBy($id)->select('id')))
            ->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /** @return Builder<Invitation> the open invitations the account issued in the interface or through a token */
    private function openIssuedBy(int $id): Builder
    {
        return Invitation::query()->open()
            ->whereRaw("created_by_actor->>'type' in (?, ?) and created_by_actor->>'id' = ?", [Actor::USER, Actor::TOKEN, (string) $id]);
    }

    /** Revokes them, one entry each. Read after the lock of the account: none is added while it is held. */
    private function revokeIssued(int $id, Actor $by): int
    {
        $open = $this->openIssuedBy($id)->orderBy('id')->lockForUpdate()->get();
        foreach ($open as $invitation) {
            $invitation->forceFill(['revoked_at' => now()])->save();
            $this->audit->record(AuditAction::InvitationRevoked, $by, $invitation, [
                'invitation' => (int) $invitation->getKey(),
                'kind' => $invitation->kind->value,
            ]);
        }

        return $open->count();
    }

    /** The invitation the account came from keeps its row, without what says who it was. */
    private function forgetOrigin(int $id): void
    {
        $this->db->table('invitations')
            ->where(fn ($any) => $any->where('redeemed_by_user_id', $id)->orWhere('reserved_user_id', $id))
            ->whereNull('for_user_id')
            ->update(['note' => null, 'redeemed_ip' => null, 'reserved_user_id' => null, 'reservation_hash' => null, 'reserved_until' => null, 'updated_at' => now()]);
    }

    /** @return list<string> every address the account is known by, for the mail that may still wait for it */
    private function addressesOf(User $account): array
    {
        $addresses = [$account->email, $account->pending_email];
        foreach ($account->identities()->get() as $identity) {
            $addresses[] = $identity->email;
        }

        return array_values(array_unique(array_filter($addresses, fn (?string $address) => $address !== null && $address !== '')));
    }
}
