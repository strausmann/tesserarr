<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Connections\ConnectionKind;
use App\Models\User;
use App\Settings\Settings;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The status page (task 19, Status.dc.html, the part "Verbindungen" and the
| migration backups): one row per connection, with its name and kind; a Plex
| that needs the sign-in again is named; the dumps written before a migration
| are listed, never offered. The self-test part follows with task 23.
*/

function statusBackups(array $files = []): string
{
    $dir = sys_get_temp_dir().'/tesserarr-status-'.bin2hex(random_bytes(6));
    mkdir($dir, 0o700, true);
    foreach ($files as $name => $bytes) {
        file_put_contents($dir.'/'.$name, str_repeat('x', $bytes));
    }
    config(['tesserarr.backup.dir' => $dir]);
    register_shutdown_function(static function () use ($dir): void {
        foreach (glob($dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    });

    return $dir;
}

it('shows one row per connection with its name and kind', function () {
    $operator = User::factory()->operator()->create();
    statusBackups();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-hd', 'name' => 'Sonarr HD', 'last_status' => ['state' => 'ok', 'version' => '4.0.11', 'latency_ms' => 90, 'error_class' => null, 'reauth_required' => false], 'last_checked_at' => now()]);
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-4k', 'name' => 'Sonarr 4K', 'last_status' => ['state' => 'unreachable', 'version' => null, 'latency_ms' => null, 'error_class' => 'timeout', 'reauth_required' => false], 'last_checked_at' => now()]);
    connectionOf(ConnectionKind::Plex, ['slug' => 'plex-a', 'name' => 'Plex A', 'last_status' => ['state' => 'unauthorized', 'version' => null, 'latency_ms' => 4, 'error_class' => 'reauth_required', 'reauth_required' => true], 'last_checked_at' => now()]);
    connectionOf(ConnectionKind::Prowlarr, ['slug' => 'prowlarr', 'name' => 'Prowlarr']);

    $this->actingAs($operator)->get('/status')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Status')
        ->has('connections', 4)
        // Plex first, then Sonarr, Radarr, Prowlarr, Syncthing; by name within a kind.
        ->where('connections.0.name', 'Plex A')->where('connections.0.kind', 'plex')->where('connections.0.reauth_required', true)->where('connections.0.state', 'unauthorized')
        ->where('connections.1.name', 'Sonarr 4K')->where('connections.1.error_class', 'timeout')
        ->where('connections.2.name', 'Sonarr HD')->where('connections.2.version', '4.0.11')
        ->where('connections.3.state', 'unchecked')
        ->missing('connections.0.api_key')->missing('connections.0.base_url'));
});

it('lists the migration backups with date, version and size, and how much room is left', function () {
    $operator = User::factory()->operator()->create();
    statusBackups([
        'pre-migrate-20261201T101500.000001Z-aaaaaaaa-0.1.0.dump' => 100,
        'pre-migrate-20261210T230000.000000Z-cccccccc-0.2.0.dump' => 300,
        'pre-migrate-20261210T230000.000000Z-cccccccc-0.2.0.dump.partial' => 9999,
    ]);

    $this->actingAs($operator)->get('/status')->assertInertia(fn (Assert $page) => $page
        ->where('backups.files.0.name', 'pre-migrate-20261210T230000.000000Z-cccccccc-0.2.0.dump')
        ->where('backups.files.0.app_version', '0.2.0')
        ->where('backups.files.0.bytes', 300)
        ->has('backups.files', 2)
        ->where('backups.total_bytes', 400)
        ->where('backups.keep', 5)
        ->where('backups.writable', true)
        ->whereType('backups.free_bytes', 'integer')
        ->missing('backups.dir')->missing('backups.path'));
});

it('uses the number of backups the operator keeps', function () {
    $operator = User::factory()->operator()->create();
    statusBackups();
    app(Settings::class)->set('backups.keep', 8, Actor::cli('test'));

    $this->actingAs($operator)->get('/status')->assertInertia(fn (Assert $page) => $page->where('backups.keep', 8));
});

it('warns about a folder that cannot be used', function () {
    $operator = User::factory()->operator()->create();
    config(['tesserarr.backup.dir' => sys_get_temp_dir().'/tesserarr-missing-'.bin2hex(random_bytes(4))]);

    $this->actingAs($operator)->get('/status')->assertInertia(fn (Assert $page) => $page->where('backups.warning', 'not_writable')->where('backups.files', []));
});

it('needs status.view', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();
    $viewer = accountWithCustomRole(Permission::ConnectionsView);
    $status = accountWithCustomRole(Permission::StatusView);
    statusBackups();

    $this->actingAs($friend)->get('/status')->assertForbidden();
    $this->actingAs($viewer)->get('/status')->assertForbidden();
    $this->actingAs($status)->get('/status')->assertOk();
});

it('offers no way to download a backup', function () {
    $operator = User::factory()->operator()->create();
    statusBackups(['pre-migrate-20261201T101500.000001Z-aaaaaaaa-0.1.0.dump' => 10]);

    $this->actingAs($operator)->get('/status/backups/pre-migrate-20261201T101500.000001Z-aaaaaaaa-0.1.0.dump')->assertNotFound();
    expect(collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'backup') && ! str_starts_with($r->uri(), 'api/'))->count())->toBe(0);
});
