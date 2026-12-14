<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Execution\PathOutsideShare;
use App\Execution\PathResolver;
use App\Indexing\FolderScanner;
use App\Indexing\InvalidIndexEntry;
use App\Indexing\KnownTree;
use App\Indexing\ScanMode;

/*
| The folder scanner (task 18a, N11) on real folders. The scanner runs the
| same on the satellite and in the central instance; what it must never do is
| read a file's name or content, follow a link, or leave the share root.
*/

it('indexes folders with entry count, child folder count, recursive size and mtime, but no file names', function () {
    $root = indexTree([
        'secret-title-of-a-file.mkv' => str_repeat('x', 100),
        'movies/' => [
            'film.mkv' => str_repeat('x', 1000),
            'extras/' => ['trailer.mkv' => str_repeat('x', 10_000)],
        ],
        'empty/' => [],
    ]);
    touch("{$root}/movies/extras", 1_700_000_000);

    $entries = scanned($root);

    expect(array_keys($entries))->toEqualCanonicalizing(['', 'movies', 'movies/extras', 'empty'])
        ->and($entries['']->toArray())->toMatchArray(['path' => '', 'entry_count' => 3, 'child_folder_count' => 2, 'size_bytes' => 11_100])
        ->and($entries['movies']->toArray())->toMatchArray(['entry_count' => 2, 'child_folder_count' => 1, 'size_bytes' => 11_000])
        ->and($entries['movies/extras']->toArray())->toMatchArray(['entry_count' => 1, 'child_folder_count' => 0, 'size_bytes' => 10_000, 'mtime' => 1_700_000_000])
        ->and($entries['empty']->toArray())->toMatchArray(['entry_count' => 0, 'child_folder_count' => 0, 'size_bytes' => 0])
        // Not in the entries, whatever their form: the name of a file is never read into one.
        ->and(json_encode(array_map(fn ($entry) => $entry->toArray(), $entries)))->not->toContain('secret-title')->not->toContain('film.mkv')->not->toContain('trailer');
});

it('reports a folder after the folders it holds, the scanned folder last', function () {
    $root = indexTree(['a/' => ['b/' => ['c/' => []]]]);

    $order = [];
    foreach ((new FolderScanner)->scan($root, '', ScanMode::Full) as $entry) {
        $order[] = $entry->path;
    }

    expect($order)->toBe(['a/b/c', 'a/b', 'a', '']);
});

it('does not follow symlinks and never leaves the share root', function () {
    $outside = indexTree(['elsewhere/' => ['huge.bin' => str_repeat('x', 5000), 'deeper/' => []]]);
    $root = indexTree(['real/' => ['file' => 'abc']]);
    symlink("{$outside}/elsewhere", "{$root}/link-out");
    symlink("{$root}/real", "{$root}/link-in");
    symlink($root, "{$root}/real/loop");

    $entries = scanned($root);

    expect(array_keys($entries))->toEqualCanonicalizing(['', 'real'])
        // A link is an entry of its folder and adds no size and no folder.
        ->and($entries['']->toArray())->toMatchArray(['entry_count' => 3, 'child_folder_count' => 1, 'size_bytes' => 3])
        ->and($entries['real']->toArray())->toMatchArray(['entry_count' => 2, 'child_folder_count' => 0, 'size_bytes' => 3]);
});

it('refuses a folder to scan that leaves the root or is not there', function (string $path) {
    $outside = indexTree(['elsewhere/' => []]);
    $root = indexTree(['inside/' => []]);
    symlink("{$outside}/elsewhere", "{$root}/inside/out");

    expect(fn () => iterator_to_array((new FolderScanner)->scan($root, $path, ScanMode::Full), false))->toThrow(PathOutsideShare::class);
})->with(['a link out of the root' => ['inside/out'], 'missing' => ['nope']]);

it('scans only the folder asked for and the ones below it', function () {
    $root = indexTree(['a/' => ['b/' => ['f' => 'xx'], 'c/' => []], 'z/' => []]);

    $entries = scanned($root, 'a');

    expect(array_keys($entries))->toEqualCanonicalizing(['a', 'a/b', 'a/c'])
        ->and($entries['a']->depth())->toBe(1)
        ->and($entries['a/b']->parentPath())->toBe('a')
        ->and($entries['a/b']->name())->toBe('b');
});

it('finds a new folder two levels deep in an incremental run although the top folder mtime is unchanged', function () {
    $root = indexTree(['top/' => ['middle/' => ['old/' => []]]]);
    ageFolders($root);
    $known = knownFrom(scanned($root));

    mkdir("{$root}/top/middle/brand-new");
    // The new folder changed the mtime of "middle" only; "top" and the root are as old as before.
    clearstatcache();
    expect(filemtime("{$root}/top"))->toBeLessThan(time() - 1000);

    $entries = scanned($root, '', ScanMode::Incremental, $known);

    expect(array_keys($entries))->toContain('top/middle/brand-new')
        ->and($entries['top/middle']->childFolderCount)->toBe(2)
        ->and($entries['top/middle']->entryCount)->toBe(2);
});

it('reads directory entries only for directories whose mtime changed and recomputes ancestor sizes', function () {
    $root = indexTree([
        'a/' => ['b/' => ['f' => str_repeat('x', 10)], 'c/' => ['g' => str_repeat('x', 20)], 'own' => str_repeat('x', 5)],
        'd/' => ['h' => str_repeat('x', 7)],
    ]);
    ageFolders($root);
    $first = scanned($root);
    $known = knownFrom($first);

    // A file added in "b": only "b" changes its mtime.
    file_put_contents("{$root}/a/b/added", str_repeat('x', 100));

    $scanner = new FolderScanner;
    $entries = scanned($root, '', ScanMode::Incremental, $known, $scanner);

    expect($scanner->readdirCalls())->toBe(1)
        // Every known folder is checked with a stat: root, a, b, c, d.
        ->and($scanner->statCalls())->toBe(5)
        ->and($entries['a/b']->sizeBytes)->toBe(110)
        ->and($entries['a/b']->entryCount)->toBe(2)
        // The ancestors were not read, and their sizes are the old ones plus the 100 bytes.
        ->and($entries['a']->sizeBytes)->toBe($first['a']->sizeBytes + 100)
        ->and($entries['']->sizeBytes)->toBe($first['']->sizeBytes + 100)
        ->and($entries['d']->sizeBytes)->toBe(7)
        ->and($entries['a']->entryCount)->toBe($first['a']->entryCount);
});

it('leaves an in-place file size change to the weekly full run', function () {
    $root = indexTree(['a/' => ['f' => str_repeat('x', 10)]]);
    ageFolders($root);
    $first = scanned($root);
    $known = knownFrom($first);

    // Overwritten in place: the folder's mtime does not move.
    file_put_contents("{$root}/a/f", str_repeat('x', 500));
    ageFolders($root);

    $incremental = scanned($root, '', ScanMode::Incremental, $known);
    $full = scanned($root, '', ScanMode::Full, $known);

    expect($incremental['a']->sizeBytes)->toBe(10)
        ->and($incremental['']->sizeBytes)->toBe(10)
        ->and($full['a']->sizeBytes)->toBe(500)
        ->and($full['']->sizeBytes)->toBe(500);
});

it('reads a folder again whose mtime is too close to the scan that saw it', function () {
    $root = indexTree(['a/' => ['f' => 'x']]);
    ageFolders($root);
    $entries = scanned($root);
    // The scan read "a" at its mtime: a change in the same second would keep that mtime.
    $racy = KnownTree::fromEntries($entries, (int) $entries['a']->mtime);

    $scanner = new FolderScanner;
    scanned($root, '', ScanMode::Incremental, $racy, $scanner);

    expect($scanner->readdirCalls())->toBe(2);
});

it('drops a known folder that vanished and counts the rest', function () {
    $root = indexTree(['keep/' => [], 'gone/' => []]);
    ageFolders($root);
    $known = knownFrom(scanned($root));

    rmdir("{$root}/gone");
    $entries = scanned($root, '', ScanMode::Incremental, $known);

    expect(array_keys($entries))->toEqualCanonicalizing(['', 'keep'])
        ->and($entries['']->childFolderCount)->toBe(1);
});

it('leaves out a folder whose name cannot be indexed, and counts it as an entry of its parent', function () {
    $root = indexTree(['fine/' => []]);
    mkdir($root."/bad\xFFname");

    $scanner = new FolderScanner;
    $entries = scanned($root, '', ScanMode::Full, null, $scanner);

    expect(array_keys($entries))->toEqualCanonicalizing(['', 'fine'])
        ->and($entries['']->entryCount)->toBe(2)
        ->and($entries['']->childFolderCount)->toBe(1)
        ->and($scanner->skippedFolders())->toBe(1);
});

it('scans an unreadable folder as gone instead of failing the scan', function () {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('root reads every folder');
    }
    $root = indexTree(['open/' => [], 'closed/' => ['f' => 'x']]);
    chmod("{$root}/closed", 0o000);

    $entries = scanned($root);
    chmod("{$root}/closed", 0o755);

    expect(array_keys($entries))->toEqualCanonicalizing(['', 'open'])
        ->and($entries['']->entryCount)->toBe(2)
        ->and($entries['']->childFolderCount)->toBe(1);
});

// I1: the satellite scans what its payload names; the scanner refuses a path that is not clean itself.
it('refuses a scan path that is not clean', function (string $path) {
    $root = indexTree(['a/' => ['b/' => []]]);

    expect(fn () => iterator_to_array((new FolderScanner)->scan($root, $path, ScanMode::Full), false))->toThrow(InvalidIndexEntry::class);
})->with(['a/./b', 'a//b', 'a/b/../b', './a', '/a', 'a/', '../x', '/etc']);

// I4: a long directory listing makes itself known.
it('calls the progress callback while it reads a long directory', function () {
    $root = indexTree(['big/' => []]);
    foreach (range(1, 25) as $i) {
        touch("{$root}/big/file{$i}");
    }
    $ticks = 0;

    iterator_to_array((new FolderScanner(10, function () use (&$ticks): void {
        $ticks++;
    }))->scan($root, '', ScanMode::Full), false);

    // 25 entries, one call per 10 read.
    expect($ticks)->toBe(2);
});

// M1 (TOCTOU): a folder swapped for another between the stat and the listing is not reported.
it('leaves out a folder that was swapped for another while it was listed', function () {
    $root = indexTree(['swap/' => ['a' => '1', 'b' => '2', 'c' => '3']]);
    $ticks = 0;

    // The tick fires on every entry read: the first one is in the root, the second in `swap`,
    // that is, while `swap` is open. Here the folder is replaced by a new one.
    $scanner = new FolderScanner(1, function () use (&$ticks, $root): void {
        if (++$ticks === 2) {
            rename("{$root}/swap", "{$root}/swap-old");
            mkdir("{$root}/swap");
            touch("{$root}/swap/other-share-file");
        }
    });
    $entries = scanned($root, scanner: $scanner);

    expect($ticks)->toBeGreaterThanOrEqual(2)
        ->and(array_keys($entries))->toBe([''])
        // What the swapped folder holds is in no count, not even the parent's folder count.
        ->and($entries['']->toArray())->toMatchArray(['entry_count' => 1, 'child_folder_count' => 0, 'size_bytes' => 0]);
});

it('keeps a folder whose listing was not disturbed', function () {
    $root = indexTree(['calm/' => ['a' => '1', 'b' => '2']]);

    $entries = scanned($root, scanner: new FolderScanner(1, fn () => null));

    expect(array_keys($entries))->toEqualCanonicalizing(['', 'calm'])->and($entries['calm']->entryCount)->toBe(2);
});

// A scope through a link inside the share would write two spellings of one folder.
it('refuses a scope that is reached through a symlink inside the share', function (string $path) {
    $root = indexTree(['real/' => ['x/' => []]]);
    symlink("{$root}/real", "{$root}/link");

    expect(fn () => iterator_to_array((new FolderScanner)->scan($root, $path, ScanMode::Full), false))
        ->toThrow(fn (PathOutsideShare $e) => $e->reason === PathOutsideShare::SYMLINK);
})->with(['the link itself' => ['link'], 'below the link' => ['link/x']]);

it('still scans a scope without a link on the way', function () {
    $root = indexTree(['real/' => ['x/' => []]]);
    symlink("{$root}/real", "{$root}/link");

    expect(array_keys(scanned($root, 'real')))->toEqualCanonicalizing(['real', 'real/x']);
});

// Codex P2: a share rooted at `/` joins without a doubled separator, so a scope there is not taken for a link.
it('does not take a scope of a share rooted at the file system root for a symlink', function () {
    // A real, readable folder directly below `/` that is no link (`/tmp`, `/etc`, ...).
    $folders = array_values(array_filter(scandir('/'), fn ($n) => ! str_starts_with($n, '.') && is_dir("/{$n}") && ! is_link("/{$n}") && is_readable("/{$n}")));
    $folder = $folders[0] ?? '';

    expect($folder)->not->toBe('');
    $scan = (new FolderScanner)->scan('/', $folder, ScanMode::Full);
    // Reading the first entry runs the path check; it must not refuse the scope as a symlink.
    expect(fn () => $scan->current())->not->toThrow(fn (PathOutsideShare $e) => $e->reason === PathOutsideShare::SYMLINK);
});

// On a network file system every resolution of the root is a round trip, and the scanner used to make three
// plus one per folder. Counted, not timed: a count does not depend on the machine.
it('resolves the share root once per scan, however many folders it holds', function (string $scope) {
    $root = indexTree([
        'a/' => ['b/' => ['c/' => ['f' => 'x']], 'd/' => []],
        'e/' => ['g/' => [], 'h/' => []],
    ]);
    PathResolver::resetRootResolutions();

    $entries = scanned($root, $scope);

    expect(count($entries))->toBeGreaterThanOrEqual(3)
        ->and(PathResolver::rootResolutions())->toBe(1);
})->with(['the whole share' => [''], 'one folder' => ['a']]);

it('still refuses a folder that leads out of the root when the root was resolved once', function () {
    $root = indexTree(['in/' => ['f' => 'x']]);
    $outside = indexTree(['secret/' => ['f' => 'x']]);
    symlink("{$outside}/secret", "{$root}/in/escape");

    $entries = scanned($root);

    expect(array_keys($entries))->toEqualCanonicalizing(['', 'in']);
});
