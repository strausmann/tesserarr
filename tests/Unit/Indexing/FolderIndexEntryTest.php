<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Indexing\FolderIndexEntry;
use App\Indexing\InvalidIndexEntry;

/*
| The wire form of a folder entry (task 18a): what a satellite may send is
| checked here, because the central instance does not trust the sender's
| paths or numbers.
*/

function entryData(array $override = []): array
{
    return ['path' => 'tv/Season 1', 'entry_count' => 3, 'child_folder_count' => 1, 'size_bytes' => 4096, 'mtime' => 1_700_000_000, ...$override];
}

it('reads the wire form back and derives parent, name and depth from the path', function () {
    $entry = FolderIndexEntry::fromArray(entryData());

    expect($entry->toArray())->toBe(entryData())
        ->and($entry->parentPath())->toBe('tv')
        ->and($entry->name())->toBe('Season 1')
        ->and($entry->depth())->toBe(2);

    $root = FolderIndexEntry::fromArray(entryData(['path' => '']));
    $top = FolderIndexEntry::fromArray(entryData(['path' => 'tv']));
    expect($root->parentPath())->toBeNull()->and($root->depth())->toBe(0)
        ->and($top->parentPath())->toBe('')->and($top->depth())->toBe(1);
});

it('refuses a path that is not a clean relative folder path', function (string $path) {
    expect(fn () => FolderIndexEntry::fromArray(entryData(['path' => $path])))->toThrow(InvalidIndexEntry::class);
})->with([
    'absolute' => ['/etc'],
    'parent segment' => ['a/../b'],
    'dot segment' => ['a/./b'],
    'empty segment' => ['a//b'],
    'trailing slash' => ['a/'],
    'NUL byte' => ["a\0b"],
    'control character' => ["a\nb"],
    'not UTF-8' => ["a\xFF"],
    'too long a name' => [str_repeat('a', 256)],
    'too long a path' => [implode('/', array_fill(0, 40, str_repeat('a', 200)))],
    'too deep' => [implode('/', array_fill(0, FolderIndexEntry::MAX_DEPTH + 1, 'a'))],
]);

it('refuses a number that is missing, negative, fractional or out of range', function (array $override) {
    expect(fn () => FolderIndexEntry::fromArray(entryData($override)))->toThrow(InvalidIndexEntry::class);
})->with([
    'negative size' => [['size_bytes' => -1]],
    'float size' => [['size_bytes' => 1.5]],
    'string count' => [['entry_count' => '3']],
    'huge count' => [['entry_count' => 2_147_483_648]],
    'huge mtime' => [['mtime' => 99_999_999_999]],
    'missing mtime' => [['mtime' => null]],
]);

it('says which field it refused but never the value', function () {
    try {
        FolderIndexEntry::fromArray(entryData(['path' => 'secret/../x']));
    } catch (InvalidIndexEntry $e) {
        expect($e->getMessage())->not->toContain('secret');

        return;
    }
    $this->fail('the path was accepted');
});
