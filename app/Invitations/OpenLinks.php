<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The open invitation links an event ends (ADR-0030): which they are, how
 * many, and their revocation, one audit entry each.
 *
 * Lock order (ADR-0025): hold() takes the invitation rows BEFORE the accounts
 * are locked, the order of a redemption, a revocation and a removal. revoke()
 * reads again, so a link made between the two is ended as well. Every method
 * that writes runs inside the transaction of the change that ends the links.
 */
final class OpenLinks
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return Builder<Invitation> the open invitations the account issued, in the interface or through an API access */
    public function issuedBy(int $userId): Builder
    {
        return Invitation::query()->open()
            ->whereRaw("created_by_actor->>'type' in (?, ?) and created_by_actor->>'id' = ?", [Actor::USER, Actor::TOKEN, (string) $userId]);
    }

    /** @return Builder<Invitation> the open invitations issued through one API access */
    public function issuedByToken(int $tokenId, int $ownerId): Builder
    {
        return Invitation::query()->open()
            ->whereRaw("created_by_actor->>'type' = ? and created_by_actor->>'id' = ? and created_by_actor->>'label' = ?", [Actor::TOKEN, (string) $ownerId, (string) $tokenId]);
    }

    /**
     * The same count for many accesses at once.
     *
     * @param  list<int>  $tokenIds
     * @return array<string, int> keyed "<owner id>:<token id>"
     */
    public function countByTokens(array $tokenIds): array
    {
        if ($tokenIds === []) {
            return [];
        }

        return Invitation::query()->open()
            ->whereRaw("created_by_actor->>'type' = ?", [Actor::TOKEN])
            ->whereIn(DB::raw("created_by_actor->>'label'"), array_map(strval(...), $tokenIds))
            ->selectRaw("created_by_actor->>'id' as owner, created_by_actor->>'label' as token, count(*) as links")
            ->groupBy(DB::raw('1'), DB::raw('2'))
            ->toBase()->get()
            ->mapWithKeys(fn (object $row) => [$row->owner.':'.$row->token => (int) $row->links])
            ->all();
    }

    /** @return Builder<Invitation> the open recovery links that open the account */
    public function recoveryFor(int $userId): Builder
    {
        return Invitation::query()->open()->where('kind', InvitationKind::Recovery->value)->where('for_user_id', $userId);
    }

    /** @return Builder<Invitation> what locking the account ends: every link it issued and every link that opens it */
    public function endedByLock(int $userId): Builder
    {
        return Invitation::query()->open()->where(fn (Builder $any) => $any
            ->whereIn('id', $this->issuedBy($userId)->select('id'))
            ->orWhereIn('id', $this->recoveryFor($userId)->select('id')));
    }

    /**
     * Locks the rows until the transaction ends.
     *
     * @param  Builder<Invitation>  $links
     */
    public function hold(Builder $links): void
    {
        (clone $links)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /**
     * @param  Builder<Invitation>  $links
     * @param  string  $reason  what ended them, for the log
     * @return int how many were revoked
     */
    public function revoke(Builder $links, Actor $by, string $reason): int
    {
        $open = (clone $links)->orderBy('id')->lockForUpdate()->get();
        foreach ($open as $invitation) {
            $this->revokeOne($invitation, $by, $reason);
        }

        return $open->count();
    }

    public function revokeOne(Invitation $invitation, Actor $by, string $reason): void
    {
        $invitation->forceFill(['revoked_at' => now()])->save();
        $this->audit->record(AuditAction::InvitationRevoked, $by, $invitation->forUser ?? $invitation, [
            'invitation' => (int) $invitation->getKey(),
            'kind' => $invitation->kind->value,
            'reason' => $reason,
        ]);
    }
}
