<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares;

/** What a media share holds (task 21a): the label of its row in the friend's list. */
enum ContentKind: string
{
    case Movies = 'movies';
    case Series = 'series';
    case Music = 'music';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $kind) => $kind->value, self::cases());
    }
}
