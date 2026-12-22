<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\MediaShares\AllowedRoots;
use App\MediaShares\ForbiddenRoots;

/*
| The folders no media share may point at, in or above (task 22b): the comparison is on the real
| path and on segment borders, the entries are normalised with realpath as well, and the optional
| list of allowed roots limits where a share may live at all.
*/

it('refuses / as a forbidden root', function () {
    expect(app(ForbiddenRoots::class)->forbids('/'))->toBeTrue();
});

it('refuses each system folder and everything below it', function (string $folder) {
    $forbidden = app(ForbiddenRoots::class);

    expect($forbidden->forbids($folder))->toBeTrue()
        ->and($forbidden->forbids($folder.'/some/deeper/folder'))->toBeTrue();
})->with(ForbiddenRoots::SYSTEM);

it('does not mistake a sibling for a system folder', function () {
    // "/usr2" is not below "/usr", "/etcetera" not below "/etc".
    expect(app(ForbiddenRoots::class)->forbids('/usr2'))->toBeFalse()
        ->and(app(ForbiddenRoots::class)->forbids('/etcetera/media'))->toBeFalse()
        ->and(app(ForbiddenRoots::class)->forbids('/srv/media'))->toBeFalse();
});

it('refuses a folder above a system folder, for example /var', function () {
    // /var holds /var/lib and /var/log: sharing it would share both.
    expect(app(ForbiddenRoots::class)->forbids('/var'))->toBeTrue()
        ->and(app(ForbiddenRoots::class)->forbids('/var/www'))->toBeFalse();
});

it('refuses the application, storage, database and backup paths of Tesserarr, below and above', function () {
    config(['tesserarr.backup.dir' => '/srv/tesserarr-backups/nightly']);
    $forbidden = app(ForbiddenRoots::class);

    foreach ([base_path(), storage_path(), database_path(), '/srv/tesserarr-backups/nightly'] as $path) {
        expect($forbidden->forbids($path))->toBeTrue($path)
            ->and($forbidden->forbids($path.'/inside'))->toBeTrue($path.'/inside');
    }
    // Above the backup folder: its parent is an ancestor of an entry.
    expect($forbidden->forbids('/srv/tesserarr-backups'))->toBeTrue()
        ->and($forbidden->forbids('/srv/tesserarr-backups2'))->toBeFalse();
});

it('refuses the writable paths of the configuration too', function () {
    config(['tesserarr.selftest.writable_paths' => ['/srv/tesserarr-writable']]);

    expect(app(ForbiddenRoots::class)->forbids('/srv/tesserarr-writable/cache'))->toBeTrue();
});

it('refuses the application path when it is reached through a symlinked entry', function () {
    // The entry in the configuration is a link; the share names the folder behind it.
    $target = mediaShareRoot('real-backups');
    $link = dirname($target).'/backups-link';
    symlink($target, $link);
    config(['tesserarr.backup.dir' => $link]);

    expect(app(ForbiddenRoots::class)->forbids($target))->toBeTrue();
});

it('refuses a plex path that resolves through a symlink to a system folder', function () {
    $link = mediaShareRoot().'/library';
    symlink('/etc', $link);
    $real = realpath($link);

    expect($real)->toBe(realpath('/etc'))
        ->and(app(ForbiddenRoots::class)->forbids((string) $real))->toBeTrue();
});

it('allows any readable path when no allowed roots are configured', function () {
    config(['tesserarr.share_roots' => null]);

    expect(app(AllowedRoots::class)->permits('/srv/anything/at/all'))->toBeTrue()
        ->and(app(AllowedRoots::class)->configured())->toBeFalse();
});

it('limits a path to the allowed roots, on segment borders', function () {
    config(['tesserarr.share_roots' => '/srv/media, /mnt/archive']);
    $allowed = app(AllowedRoots::class);

    expect($allowed->permits('/srv/media'))->toBeTrue()
        ->and($allowed->permits('/srv/media/tv'))->toBeTrue()
        ->and($allowed->permits('/mnt/archive/old'))->toBeTrue()
        ->and($allowed->permits('/srv/media2'))->toBeFalse()
        ->and($allowed->permits('/srv'))->toBeFalse();
});

it('permits nothing when the allowed roots hold no usable entry', function () {
    config(['tesserarr.share_roots' => 'relative/path']);

    expect(app(AllowedRoots::class)->permits('/srv/media'))->toBeFalse();
});

it('closes the spool, backup and cache folders of the system and the data folders of the web server', function (string $path) {
    $forbidden = app(ForbiddenRoots::class);

    expect($forbidden->forbids($path))->toBeTrue()
        ->and($forbidden->forbids($path.'/sub'))->toBeTrue();
})->with(['/var/spool', '/var/backups', '/var/cache', '/data/caddy', '/config/caddy']);

it('closes /data and /config only through the web server folders below them', function () {
    $forbidden = app(ForbiddenRoots::class);

    // A mount straight on /data or /config holds the Caddy folders: it cannot be a share.
    expect($forbidden->forbids('/data'))->toBeTrue()
        ->and($forbidden->forbids('/config'))->toBeTrue()
        // A folder next to them stays free, and so does a sibling that only starts with the same letters.
        ->and($forbidden->forbids('/data/media'))->toBeFalse()
        ->and($forbidden->forbids('/config/media'))->toBeFalse()
        ->and($forbidden->forbids('/data/caddyx'))->toBeFalse()
        ->and($forbidden->forbids('/config/caddyx'))->toBeFalse();
});
