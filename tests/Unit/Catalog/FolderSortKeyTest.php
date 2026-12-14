<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Catalog\FolderSortKey;
use App\Indexing\FolderIndex;

it('sorts and indexes by a key without leading articles and with folded umlauts', function (string $name, string $key) {
    expect((new FolderSortKey)->of($name))->toBe($key);
})->with([
    'article der' => ['Der Glasbläser', 'glasblaser'],
    'article die' => ['Die Leuchtturmwärterin', 'leuchtturmwarterin'],
    'article das' => ['Das Boot', 'boot'],
    'article the' => ['The Matrix', 'matrix'],
    'article a' => ['A Beautiful Mind', 'beautiful mind'],
    'article an' => ['An Education', 'education'],
    'an article alone is the name' => ['Die', 'die'],
    'a word that only starts like an article' => ['Dasboot', 'dasboot'],
    'theater is not "the"' => ['Theater', 'theater'],
    'umlaut' => ['Ärger im Paradies', 'arger im paradies'],
    'eszett' => ['Straße', 'strasse'],
    'accent' => ['Éclair', 'eclair'],
    'slashed o' => ['Ølberg', 'olberg'],
    'ligature' => ['Æon Flux', 'aeon flux'],
    'case and spaces' => ['  ABEND   Licht ', 'abend licht'],
]);

it('groups digits and other characters under #', function (string $name) {
    $key = (new FolderSortKey)->of($name);

    expect($key)->toStartWith('#')->and(FolderSortKey::letter($key))->toBe('#');
})->with(['12 Years a Slave', '(Cover)', '日本の夜', 'Война', '_hidden', '🎬 Kino']);

it('gives a letter name the letter of its key', function () {
    $keys = new FolderSortKey;

    expect(FolderSortKey::letter($keys->of('Der Glasbläser')))->toBe('g')
        ->and(FolderSortKey::letter($keys->of('Zorro')))->toBe('z');
});

it('orders the keys byte by byte with everything that is no letter first', function () {
    $keys = new FolderSortKey;
    $names = ['Zorro', 'Abend', 'Äpfel', '9 Songs', 'Der Glasbläser', 'Béla', '日本', 'Atlas'];
    $sorted = $names;
    usort($sorted, fn (string $a, string $b) => strcmp($keys->of($a), $keys->of($b)));

    expect($sorted)->toBe(['9 Songs', '日本', 'Abend', 'Äpfel', 'Atlas', 'Béla', 'Der Glasbläser', 'Zorro']);
});

it('writes the key when it indexes a folder', function () {
    $share = indexedShare(['Der Glasbläser', 'Straße']);

    expect(FolderIndex::query()->where('media_share_id', $share->id)->orderBy('path')->pluck('sort_key', 'path')->all())
        ->toBe(['' => '#', 'Der Glasbläser' => 'glasblaser', 'Straße' => 'strasse']);
});
