<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\Plex\PlexWebLink;

/*
| The two forms of a link into Plex Web that are proven (task 22c). They differ in one slash on purpose, and these
| tests pin the text exactly: the library form was tried on a real server on 15 December 2026
| (docs/measurements/plex-web-link.md), the item form is the one Overseerr builds.
*/

const LINK_MACHINE = '0123456789abcdef0123456789abcdef01234567';

it('builds the library link of the proven form', function () {
    expect(PlexWebLink::library(LINK_MACHINE, '3'))
        ->toBe('https://app.plex.tv/desktop/#!/media/0123456789abcdef0123456789abcdef01234567/com.plexapp.plugins.library?source=3');
});

it('builds the item link of the proven form, with the slash before the hash left out', function () {
    expect(PlexWebLink::item(LINK_MACHINE, '12345'))
        ->toBe('https://app.plex.tv/desktop#!/server/0123456789abcdef0123456789abcdef01234567/details?key=%2Flibrary%2Fmetadata%2F12345');
});

it('builds the home link', function () {
    expect(PlexWebLink::home())->toBe('https://app.plex.tv/desktop/');
});

it('encodes the keys', function () {
    expect(PlexWebLink::library(LINK_MACHINE, 'a b%'))->toEndWith('?source=a%20b%25')
        ->and(PlexWebLink::item(LINK_MACHINE, 'ä&='))->toEndWith('%2Fmetadata%2F%C3%A4%26%3D');
});

it('refuses a key that would change what the link opens', function (string $key) {
    expect(fn () => PlexWebLink::library(LINK_MACHINE, $key))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PlexWebLink::item(LINK_MACHINE, $key))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PlexWebLink::library($key, '1'))->toThrow(InvalidArgumentException::class);
})->with(['a slash' => 'a/b', 'a question mark' => 'a?b', 'a hash' => 'a#b', 'empty' => '']);
