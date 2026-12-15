<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Plex;

use InvalidArgumentException;

/**
 * The links into Plex Web at app.plex.tv (task 22c). They are built here, from the identifier of the server and the
 * key of a library or an item, and never from the address of the server: a friend who follows one learns nothing
 * about where the server is, and Plex decides who may open it (the link only works for a person who is signed in
 * at plex.tv and may use the server).
 *
 * Two forms are proven, and they differ in one slash on purpose (`desktop/#!` for a library, `desktop#!` for an
 * item): the library link was tried on a real server on 15 December 2026 (docs/measurements/plex-web-link.md), the
 * item link is the one Overseerr builds. PlexWebLinkTest pins both exactly; a "tidied" form that works in the
 * browser by luck is not what is proven.
 */
final class PlexWebLink
{
    private const BASE = 'https://app.plex.tv/desktop';

    /** The opening page of Plex Web, for a server whose identifier is not known (yet). */
    public static function home(): string
    {
        return self::BASE.'/';
    }

    /** A library, as the person sees it in Plex Web. */
    public static function library(string $machineIdentifier, string $sectionKey): string
    {
        return self::BASE.'/#!/media/'.self::part($machineIdentifier).'/com.plexapp.plugins.library?source='.self::part($sectionKey);
    }

    /** One title (a movie, a series), by its rating key. For the titles of 0.2.0; nothing builds it before. */
    public static function item(string $machineIdentifier, string $ratingKey): string
    {
        return self::BASE.'#!/server/'.self::part($machineIdentifier).'/details?key=%2Flibrary%2Fmetadata%2F'.self::part($ratingKey);
    }

    /** A key that could end the part it sits in is no key: it would change what the link opens. */
    private static function part(string $value): string
    {
        if ($value === '' || strpbrk($value, '/?#') !== false) {
            throw new InvalidArgumentException('A Plex link part must not be empty or contain / ? #.');
        }

        return rawurlencode($value);
    }
}
