<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares;

/**
 * The path mappings of a media share (Spec 16.1): prefix pairs that translate
 * a path as the execution site sees it (`from`) into the path as Plex or an
 * Arr service sees it (`to`). They exist in the data model since 0.1.0 and
 * are used and shown from 0.2.0 (Spec 16.17 e): nothing in 0.1.0 offers a
 * field for them, reads them out or sets them by a command.
 *
 * This is the validation, run by the model on every write: a list of at most
 * MAX_ENTRIES entries, each exactly {from, to}, both clean absolute paths
 * (AbsolutePath), and no `from` twice. Anything else is InvalidMediaShare.
 */
final class PathMappings
{
    public const MAX_ENTRIES = 32;

    public const MAX_PATH_LENGTH = AbsolutePath::MAX_LENGTH;

    /**
     * @return list<array{from: string, to: string}>|null null for "no mappings"
     *
     * @throws InvalidMediaShare
     */
    public static function normalise(mixed $mappings): ?array
    {
        if ($mappings === null || $mappings === []) {
            return null;
        }
        if (! is_array($mappings) || ! array_is_list($mappings) || count($mappings) > self::MAX_ENTRIES) {
            throw new InvalidMediaShare('Path mappings must be a list of at most '.self::MAX_ENTRIES.' entries.');
        }

        $clean = [];
        $sources = [];
        foreach ($mappings as $entry) {
            if (! is_array($entry) || array_keys($entry) !== ['from', 'to'] && array_keys($entry) !== ['to', 'from']) {
                throw new InvalidMediaShare('A path mapping is a pair of "from" and "to".');
            }
            $from = AbsolutePath::clean($entry['from']);
            if (isset($sources[$from])) {
                throw new InvalidMediaShare('A path mapping source may appear only once.');
            }
            $sources[$from] = true;
            $clean[] = ['from' => $from, 'to' => AbsolutePath::clean($entry['to'])];
        }

        return $clean;
    }
}
