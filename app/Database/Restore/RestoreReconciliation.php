<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Database\Backup\RestoreFailed;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * The one step between loading a backup and putting it in use (ADR-0034):
 * EndAccess, then CarryOver, then the entry in the log of the restored
 * database, all in one transaction there. Whatever fails leaves the restored
 * copy unused.
 */
final class RestoreReconciliation
{
    private const CONNECTION = 'tesserarr_restored';

    public function __construct(
        private readonly EndAccess $end,
        private readonly CarryOver $carry,
    ) {}

    /**
     * @param  array<string, mixed>  $target  the configuration of the restored database
     * @param  CurrentState|null  $current  what the database in use says; null after a pg_restore by hand
     * @param  string|null  $backup  the name of the backup, for the log
     * @param  bool  $mustCompare  refuse when the backup cannot be compared
     *
     * @throws RestoreFailed when $mustCompare and nothing could be compared
     */
    public function run(array $target, ?CurrentState $current, ?string $backup, bool $mustCompare): RestoreOutcome
    {
        // The configuration carries the name of the live connection; models
        // write by that name, so the restored database needs its own.
        /** @var Connection $db */
        $db = DB::connectUsing(self::CONNECTION, ['name' => self::CONNECTION] + $target, true);
        try {
            return $db->transaction(function () use ($db, $current, $backup, $mustCompare): RestoreOutcome {
                if ($current === null && ! $db->getSchemaBuilder()->hasTable('users')) {
                    throw new RestoreFailed('there is no table of accounts in the database, load the dump with pg_restore first');
                }
                // Compared first: ending access deletes what the comparison reads (sessions).
                $carried = $current === null ? null : $this->carry->apply($current, $db, self::CONNECTION);
                if ($mustCompare && $carried?->notCompared !== null) {
                    throw new RestoreFailed(sprintf(
                        'the backup cannot be compared: %s. Add --without-comparison to restore it all the same; what was revoked, locked or removed since the backup would come back, PGP keys included',
                        $carried->notCompared,
                    ));
                }
                // Without a comparison the keys of the backup apply as they are.
                $keys = $carried === null || $carried->notCompared !== null ? UncomparedKeys::mark($db) : null;
                $ended = $this->end->apply($db, $current?->records->highestEpoch ?? 0);
                if ($db->getSchemaBuilder()->hasTable('audit_entries')) {
                    DB::usingConnection(self::CONNECTION, fn () => app(AuditLogger::class)->record(
                        AuditAction::DatabaseRestored,
                        Actor::console(),
                        null,
                        ($backup === null ? [] : ['backup' => $backup]) + $ended->toContext() + ($carried?->toContext() ?? []) + ($keys === null ? [] : ['pgp_unchecked' => $keys->with, 'addresses_unconfirmed' => $keys->addresses]),
                    ));
                }

                return new RestoreOutcome($ended, $carried, $keys);
            });
        } finally {
            DB::purge(self::CONNECTION);
        }
    }
}
