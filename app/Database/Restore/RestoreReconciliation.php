<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * The one step between loading a backup and putting it in use (ADR-0034):
 * EndAccess, then CarryOver, then the entry in the log of the restored
 * database, all in one transaction there. The database in use is only read.
 * Whatever fails leaves the restored copy unused.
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
     * @param  Connection|null  $current  the database it is to replace; null when there is nothing to compare with
     * @param  string|null  $backup  the name of the backup, for the log
     * @param  bool  $compare  false after a pg_restore by hand: there is no other database
     */
    public function run(array $target, ?Connection $current, ?string $backup, bool $compare = true): RestoreOutcome
    {
        // The configuration carries the name of the live connection; models
        // write by that name, so the restored database needs its own.
        /** @var Connection $db */
        $db = DB::connectUsing(self::CONNECTION, ['name' => self::CONNECTION] + $target, true);
        try {
            return $db->transaction(function () use ($db, $current, $backup, $compare): RestoreOutcome {
                $ended = $this->end->apply($db);
                $carried = $compare ? $this->carry->apply($current, $db, self::CONNECTION) : null;
                if ($db->getSchemaBuilder()->hasTable('audit_entries')) {
                    DB::usingConnection(self::CONNECTION, fn () => app(AuditLogger::class)->record(
                        AuditAction::DatabaseRestored,
                        Actor::console(),
                        null,
                        ($backup === null ? [] : ['backup' => $backup]) + $ended->toContext() + ($carried?->toContext() ?? []),
                    ));
                }

                return new RestoreOutcome($ended, $carried);
            });
        } finally {
            DB::purge(self::CONNECTION);
        }
    }
}
