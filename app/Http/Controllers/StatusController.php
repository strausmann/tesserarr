<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Authorization\Permission;
use App\Connections\ConnectionLinks;
use App\Connections\ConnectionTestRun;
use App\Database\Backup\BackupInventory;
use App\Database\Backup\PreMigrateBackups;
use App\Models\User;
use App\Settings\SettingsRegistry;
use App\Status\StatusOverview;
use Illuminate\Container\Attributes\CurrentUser;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The status page (task 19, Status.dc.html): one row per connection, with its
 * name and kind and the state of its last test, and the backups written before
 * a migration. Needs `status.view` (route `can:`). The self-test and the health
 * checks come with task 23; the live updates with task 22.
 *
 * Task P12 adds the satellites and the live progress of "Test all" (ConnectionTestRun). Each prop is a closure, so a live
 * reload of `connections` or `satellites` computes only what it asks for.
 *
 * The rows are those of ConnectionView (no address, no key) plus the link "Open" for a viewer who also has
 * `connections.view` (task 22c; `status.view` alone gets none). The backup list
 * names files and numbers, never a path, and offers no download: a dump holds
 * every table.
 */
final class StatusController extends Controller
{
    public function __invoke(SettingsRegistry $settings, #[CurrentUser] User $viewer): Response
    {
        // The satellites and the connections are one computation (StatusOverview), read once however many props ask.
        $health = null;
        $withShares = $viewer->can(Permission::SharesManage->value);
        $overview = function () use (&$health, $viewer, $withShares): array {
            return $health ??= StatusOverview::health(now(), $viewer, $withShares);
        };

        return Inertia::render('Status', [
            'connections' => fn () => $overview()['connections'],
            'satellites' => fn () => $overview()['satellites'],
            // Whether the column "Open" is for this viewer at all: only with `connections.view` besides `status.view`.
            'can_open' => ConnectionLinks::canOpen($viewer),
            // "Test all" starts requests to the services: only for somebody who may change connections.
            // The link from a satellite row to its page: only for somebody who may manage satellites.
            'can_open_satellites' => $viewer->can(Permission::SatellitesManage->value),
            // The names of the media shares of a satellite: only with `shares.manage`, and then the rows carry them.
            'can_see_shares' => $withShares,
            'can_test' => $viewer->can(Permission::ConnectionsManage->value),
            // Where a run of "Test all" is, or null: every viewer sees that one is running, none sees more than the slug.
            'test_run' => fn () => ConnectionTestRun::progress(),
            // How the last run ended (done, cancelled, did not start), for a while after it, or null.
            'test_result' => fn () => ConnectionTestRun::result(),
            'backups' => fn () => (new BackupInventory((string) config('tesserarr.backup.dir'), $this->keep($settings)))->read(),
        ]);
    }

    private function keep(SettingsRegistry $settings): int
    {
        try {
            return $settings->backupKeep();
        } catch (InvalidArgumentException) {
            // A refused value is reported by tesserarr:migrate; the page shows the default.
            return PreMigrateBackups::KEEP;
        }
    }
}
