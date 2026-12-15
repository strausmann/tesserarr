<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionLinks;
use App\Connections\ConnectionView;
use App\Database\Backup\BackupInventory;
use App\Database\Backup\PreMigrateBackups;
use App\Models\User;
use App\Settings\SettingsRegistry;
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
 * The rows are those of ConnectionView (no address, no key) plus the link "Open" for a viewer who also has
 * `connections.view` (task 22c; `status.view` alone gets none). The backup list
 * names files and numbers, never a path, and offers no download: a dump holds
 * every table.
 */
final class StatusController extends Controller
{
    public function __invoke(SettingsRegistry $settings, #[CurrentUser] User $viewer): Response
    {
        $order = array_flip(ConnectionKind::values());
        $connections = Connection::query()->get()
            ->sortBy([fn (Connection $a, Connection $b) => $order[$a->kind->value] <=> $order[$b->kind->value], fn (Connection $a, Connection $b) => strcasecmp($a->name, $b->name)])
            ->map(fn (Connection $c) => ConnectionView::row($c) + ['open_url' => ConnectionLinks::forViewer($viewer, $c)])->values()->all();

        try {
            $keep = $settings->backupKeep();
        } catch (InvalidArgumentException) {
            // A refused value is reported by tesserarr:migrate; the page shows the default.
            $keep = PreMigrateBackups::KEEP;
        }

        return Inertia::render('Status', [
            'connections' => $connections,
            // Whether the column "Open" is for this viewer at all: only with `connections.view` besides `status.view`.
            'can_open' => ConnectionLinks::canOpen($viewer),
            'backups' => (new BackupInventory((string) config('tesserarr.backup.dir'), $keep))->read(),
        ]);
    }
}
