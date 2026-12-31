<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Authorization\RoleGuard;
use App\Concurrency\ConcurrencyBarrier;
use App\Indexing\FolderIndex;
use App\Indexing\FolderIndexEntry;
use App\Indexing\InvalidIndexEntry;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;

/**
 * Change the rules of many folders of one share in one step (task 21, bulk
 * actions of the level browser and the CLI). All or nothing: one transaction,
 * and a path that is not clean, a folder the index does not know (when
 * granting), an account that does not exist, no path or more than MAX_PATHS
 * refuses the whole action before anything is written. Paths come from the
 * page, never typed, so an unknown one means a stale page or a forged request.
 *
 * Granting twice is no error (the rule is there once); the answer counts what
 * changed and what was already as asked. One audit entry per folder whose rule
 * really changed (the path in it, the rules the change wrote or removed, not the
 * ones asked for), written in the same transaction as the change: if an entry
 * cannot be written, no rule changes. A revoke also says which paths had no rule
 * to take away and which stay visible through another rule.
 */
final class BulkGrantAction
{
    public const MAX_PATHS = 500;

    public function __construct(private readonly ConnectionInterface $db, private readonly AuditLogger $audit, private readonly GrantRules $rules, private readonly RoleGuard $guard, private readonly ConcurrencyBarrier $barrier) {}

    /**
     * @param  list<string>  $paths
     *
     * @throws InvalidBulkAction
     */
    public function apply(Actor $actor, ?User $by, MediaShare $share, array $paths, GrantChange $change): BulkResult
    {
        $paths = array_values(array_unique($paths));
        if ($paths === []) {
            throw new InvalidBulkAction(InvalidBulkAction::EMPTY);
        }
        if (count($paths) > self::MAX_PATHS) {
            throw new InvalidBulkAction(InvalidBulkAction::TOO_MANY);
        }
        foreach ($paths as $path) {
            try {
                FolderIndexEntry::assertCleanPath($path);
            } catch (InvalidIndexEntry) {
                throw new InvalidBulkAction(InvalidBulkAction::INVALID_PATH);
            }
        }

        $account = null;
        if ($change->userId !== null) {
            $account = User::query()->find($change->userId);
            if ($account === null) {
                throw new InvalidBulkAction(InvalidBulkAction::UNKNOWN_USER);
            }
        }

        return $this->db->transaction(function () use ($actor, $by, $share, $paths, $change, $account): BulkResult {
            // A grant is not made with a session that a lock or a recovery ended meanwhile (ADR-0030).
            // Both accounts in id order, and the session of the acting one: the insert locks the receiving account
            // (foreign key), so two accounts granting each other at once would otherwise deadlock.
            $this->guard->lockAccounts($by === null ? [] : [$by], [$account]);
            $this->barrier->reached('grants.locked');
            if ($change->grant) {
                $known = FolderIndex::query()->where('media_share_id', $share->getKey())->whereIn('path', array_values(array_filter($paths, fn (string $p) => $p !== '')))->lockForUpdate()->pluck('path')->all();
                foreach ($paths as $path) {
                    if ($path !== '' && ! in_array($path, $known, true)) {
                        throw new InvalidBulkAction(InvalidBulkAction::UNKNOWN_PATH);
                    }
                }
            }

            $changed = 0;
            $noRule = [];
            $audience = $account === null ? 'all' : 'user';
            foreach ($paths as $path) {
                if ($change->grant) {
                    $created = Grant::query()->firstOrCreate(
                        ['media_share_id' => $share->getKey(), 'relative_path' => $path, 'user_id' => $change->userId],
                        ['created_by' => $by?->getKey()],
                    );
                    if (! $created->wasRecentlyCreated) {
                        // A rule whose folder was lost is written again, active: the operator says it is this folder.
                        if ($created->orphaned_at === null) {
                            continue;
                        }
                        $created->forceFill(['orphaned_at' => null, 'created_by' => $by?->getKey() ?? $created->created_by])->save();
                    }
                } else {
                    $removed = Grant::query()->where('media_share_id', $share->getKey())->where('relative_path', $path)
                        ->when($change->userId === null, fn ($q) => $q->whereNull('user_id'), fn ($q) => $q->where('user_id', $change->userId))
                        ->delete();
                    if ($removed === 0) {
                        $noRule[] = $path;

                        continue;
                    }
                }

                $changed++;
                $this->audit->record(
                    $change->grant ? AuditAction::GrantCreated : AuditAction::GrantDeleted,
                    $actor,
                    $share,
                    ['share' => $share->name, 'path' => $path, 'count' => 1, 'changed' => 1, 'audience' => $audience, 'user' => $account?->getKey()],
                );
            }

            $stillVisible = $change->grant ? [] : $this->rules->coveredAfterRevoke($share, $paths, $change->userId);

            return new BulkResult($changed, count($paths) - $changed, $noRule, $stillVisible);
        }, 3);
    }
}
