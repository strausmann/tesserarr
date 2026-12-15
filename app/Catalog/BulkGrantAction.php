<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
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
 * changed and what was already as asked. One audit entry per action, with the
 * count, and the path when it is exactly one.
 */
final class BulkGrantAction
{
    public const MAX_PATHS = 500;

    public function __construct(private readonly ConnectionInterface $db, private readonly AuditLogger $audit) {}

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
            if ($change->grant) {
                $known = FolderIndex::query()->where('media_share_id', $share->getKey())->whereIn('path', array_values(array_filter($paths, fn (string $p) => $p !== '')))->pluck('path')->all();
                foreach ($paths as $path) {
                    if ($path !== '' && ! in_array($path, $known, true)) {
                        throw new InvalidBulkAction(InvalidBulkAction::UNKNOWN_PATH);
                    }
                }
            }

            $changed = 0;
            foreach ($paths as $path) {
                $rule = Grant::query()->where('media_share_id', $share->getKey())->where('relative_path', $path)
                    ->when($change->userId === null, fn ($q) => $q->whereNull('user_id'), fn ($q) => $q->where('user_id', $change->userId));
                if ($change->grant) {
                    $created = Grant::query()->firstOrCreate(
                        ['media_share_id' => $share->getKey(), 'relative_path' => $path, 'user_id' => $change->userId],
                        ['created_by' => $by?->getKey()],
                    );
                    $changed += $created->wasRecentlyCreated ? 1 : 0;
                } else {
                    $changed += $rule->delete();
                }
            }

            $this->audit->record(
                $change->grant ? AuditAction::GrantCreated : AuditAction::GrantDeleted,
                $actor,
                $share,
                ['share' => $share->name, 'count' => count($paths), 'changed' => $changed, 'audience' => $account === null ? 'all' : 'user', 'user' => $account?->username]
                    + (count($paths) === 1 ? ['path' => $paths[0]] : []),
            );

            return new BulkResult($changed, count($paths) - $changed);
        }, 3);
    }
}
