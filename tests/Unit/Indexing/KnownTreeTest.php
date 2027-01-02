<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Indexing\FolderIndexEntry;
use App\Indexing\KnownTree;

/*
| What an earlier scan knew (task 18a). A folder's own file bytes are its
| recursive size minus the sizes of its folders; that only holds when both
| come from the same scan.
*/

it('hands out the direct file bytes of a folder and the names of its folders', function () {
    $tree = new KnownTree;
    $tree->add(new FolderIndexEntry('a', 3, 0, 20, 5), 100);
    $tree->add(new FolderIndexEntry('', 4, 1, 120, 5), 100);

    $known = $tree('');

    expect($known->ownFileBytes)->toBe(100)->and($known->childNames)->toBe(['a']);
});

// Codex on PR 234: a scan that stopped after a child but before its parent left two generations in the table.
it('does not trust a parent that is older than one of its folders', function () {
    $tree = new KnownTree;
    // The child grew from 10 to 20 bytes in a scan that was cut off before it wrote the parent (100 own bytes, 110 in all).
    $tree->add(new FolderIndexEntry('a', 3, 0, 20, 5), 200);
    $tree->add(new FolderIndexEntry('', 4, 1, 110, 5), 100);

    expect($tree(''))->toBeNull()
        // The child itself has no folders below it and is fine.
        ->and($tree('a'))->not->toBeNull();
});

it('trusts a parent of the same scan as its folders', function () {
    $tree = new KnownTree;
    $tree->add(new FolderIndexEntry('a', 3, 0, 20, 5), 100);
    $tree->add(new FolderIndexEntry('', 4, 1, 120, 5), 100);

    expect($tree(''))->not->toBeNull();
});

// A scan that wrote the parent and stopped before it removed what was gone: the row of the folder that is no longer
// counted in the parent's size is older than the parent. The subtraction stays non-negative and is wrong.
it('does not trust a parent that is newer than one of its folders', function () {
    $tree = new KnownTree;
    $tree->add(new FolderIndexEntry('a', 3, 0, 20, 5), 100);
    $tree->add(new FolderIndexEntry('', 4, 1, 120, 5), 300);

    expect($tree(''))->toBeNull()->and($tree('a'))->not->toBeNull();
});

it('keeps the folders beside a replaced subtree trusted, two levels up', function () {
    $tree = new KnownTree;
    $tree->add(new FolderIndexEntry('a/x', 1, 0, 10, 5), 100);
    $tree->add(new FolderIndexEntry('a/y', 1, 0, 30, 5), 100);
    $tree->add(new FolderIndexEntry('a', 2, 2, 45, 5), 100);
    $tree->add(new FolderIndexEntry('b', 1, 0, 50, 5), 100);
    $tree->add(new FolderIndexEntry('', 2, 2, 100, 5), 100);

    $tree->replaceSubtree('a/x', [new FolderIndexEntry('a/x', 2, 0, 25, 6)], 400);

    expect($tree('a')?->ownFileBytes)->toBe(5)
        ->and($tree('')?->ownFileBytes)->toBe(5)
        ->and($tree('a/x')?->scannedAt)->toBe(400)
        ->and($tree('a/y'))->not->toBeNull();
});

it('keeps the folders above a replaced subtree trusted', function () {
    $tree = new KnownTree;
    $tree->add(new FolderIndexEntry('a', 3, 0, 10, 5), 100);
    $tree->add(new FolderIndexEntry('', 4, 1, 110, 5), 100);

    $tree->replaceSubtree('a', [new FolderIndexEntry('a', 3, 0, 20, 5)], 400);

    expect($tree('')->ownFileBytes)->toBe(100)->and($tree('a'))->not->toBeNull();
});

// Codex on PR 234: PHP turns the array key '2026' into an integer.
it('replaces a subtree of a tree that holds numeric folder names', function () {
    $tree = new KnownTree;
    $tree->add(new FolderIndexEntry('2026', 1, 0, 5, 5), 100);
    $tree->add(new FolderIndexEntry('a', 1, 0, 10, 5), 100);
    $tree->add(new FolderIndexEntry('', 3, 2, 115, 5), 100);

    $replaced = $tree->replaceSubtree('a', [new FolderIndexEntry('a', 1, 0, 20, 5)], 400);

    expect($replaced)->toBeTrue()
        ->and($tree('2026'))->not->toBeNull()
        ->and($tree('')->ownFileBytes)->toBe(100)
        ->and($tree('')->childNames)->toBe(['2026', 'a']);
});
