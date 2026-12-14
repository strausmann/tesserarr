<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Database\Backup\BackupInventory;

/*
| The list of the backups that tesserarr:migrate writes before a migration,
| for the status page (task 19): the own files only, newest first, with their
| date, app version and size, the sum, how many are kept and how much room is
| left; a warning when nothing can be written or the room is under twice the
| size of the last backup. Only a listing: no file is read, opened or offered.
*/

function backupDirectory(): string
{
    $dir = sys_get_temp_dir().'/tesserarr-inventory-'.bin2hex(random_bytes(6));
    mkdir($dir, 0o700, true);
    register_shutdown_function(static function () use ($dir): void {
        foreach (glob($dir.'/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f) || is_link($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir);
    });

    return $dir;
}

function backupFile(string $dir, string $name, int $bytes): void
{
    file_put_contents($dir.'/'.$name, str_repeat('x', $bytes));
}

const BACKUP_A = 'pre-migrate-20261201T101500.000001Z-aaaaaaaa-0.1.0.dump';
const BACKUP_B = 'pre-migrate-20261205T080000.123456Z-bbbbbbbb-0.2.0-rc.1.dump';
const BACKUP_C = 'pre-migrate-20261210T230000.000000Z-cccccccc-0.2.0.dump';

it('lists only its own backups, newest first, with date, version and size', function () {
    $dir = backupDirectory();
    backupFile($dir, BACKUP_B, 200);
    backupFile($dir, BACKUP_A, 100);
    backupFile($dir, BACKUP_C, 300);

    $inventory = (new BackupInventory($dir, 5, fn () => 10_000_000.0))->read();

    expect(array_column($inventory['files'], 'name'))->toBe([BACKUP_C, BACKUP_B, BACKUP_A])
        ->and($inventory['files'][0])->toBe(['name' => BACKUP_C, 'created_at' => '2026-12-10T23:00:00+00:00', 'app_version' => '0.2.0', 'bytes' => 300])
        ->and($inventory['files'][1]['app_version'])->toBe('0.2.0-rc.1')
        ->and($inventory['files'][1]['created_at'])->toBe('2026-12-05T08:00:00+00:00')
        ->and($inventory['total_bytes'])->toBe(600)
        ->and($inventory['keep'])->toBe(5)
        ->and($inventory['free_bytes'])->toBe(10_000_000)
        ->and($inventory['warning'])->toBeNull()
        ->and($inventory['writable'])->toBeTrue();
});

it('leaves out partial dumps, other files, folders and links', function () {
    $dir = backupDirectory();
    backupFile($dir, BACKUP_A, 100);
    backupFile($dir, BACKUP_B.'.partial', 5000);
    backupFile($dir, 'notes.txt', 10);
    backupFile($dir, 'pre-migrate-garbage.dump', 10);
    backupFile($dir, 'pre-migrate-20261201T101500.000001Z-aaaaaaaa-0.1.0.dump.bak', 10);
    mkdir($dir.'/'.BACKUP_C);
    symlink($dir.'/'.BACKUP_A, $dir.'/pre-migrate-20261211T000000.000000Z-dddddddd-0.3.0.dump');

    $inventory = (new BackupInventory($dir, 5, fn () => 1e9))->read();

    expect(array_column($inventory['files'], 'name'))->toBe([BACKUP_A])->and($inventory['total_bytes'])->toBe(100);
    @rmdir($dir.'/'.BACKUP_C);
});

it('warns when the room is under twice the size of the last backup', function (float $free, ?string $warning) {
    $dir = backupDirectory();
    backupFile($dir, BACKUP_A, 900);
    backupFile($dir, BACKUP_C, 400);

    $inventory = (new BackupInventory($dir, 5, fn () => $free))->read();

    expect($inventory['warning'])->toBe($warning);
})->with([
    'plenty' => [10_000.0, null],
    'exactly twice' => [800.0, null],
    'one byte under twice' => [799.0, 'low_space'],
    'none' => [0.0, 'low_space'],
]);

it('measures against the newest backup, not the largest', function () {
    $dir = backupDirectory();
    backupFile($dir, BACKUP_A, 5000);   // the old, large one
    backupFile($dir, BACKUP_C, 10);

    expect((new BackupInventory($dir, 5, fn () => 100.0))->read()['warning'])->toBeNull();
});

it('does not warn about room when there is no backup yet', function () {
    expect((new BackupInventory(backupDirectory(), 5, fn () => 0.0))->read())->toMatchArray(['files' => [], 'total_bytes' => 0, 'warning' => null]);
});

it('warns when the folder cannot be written', function () {
    $dir = backupDirectory();
    backupFile($dir, BACKUP_A, 100);
    chmod($dir, 0o500);

    $inventory = (new BackupInventory($dir, 5, fn () => 1e9))->read();
    chmod($dir, 0o700);

    // A root user can write anywhere; the test is about the check, which asks the folder.
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('running as root');
    }
    expect($inventory['writable'])->toBeFalse()->and($inventory['warning'])->toBe('not_writable')->and($inventory['files'])->toHaveCount(1);
});

it('warns when the folder does not exist, and lists nothing', function () {
    $inventory = (new BackupInventory(sys_get_temp_dir().'/tesserarr-no-such-'.bin2hex(random_bytes(4)), 5, fn () => 1e9))->read();

    expect($inventory)->toMatchArray(['files' => [], 'total_bytes' => 0, 'writable' => false, 'warning' => 'not_writable']);
});

it('has no way to read or hand out a backup', function () {
    // The dumps hold every table. The inventory returns names and numbers: no path, no content.
    $dir = backupDirectory();
    backupFile($dir, BACKUP_A, 10);

    $inventory = (new BackupInventory($dir, 5, fn () => 1e9))->read();

    expect(json_encode($inventory))->not->toContain($dir)
        ->and(array_keys($inventory['files'][0]))->toBe(['name', 'created_at', 'app_version', 'bytes']);
});
