<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

/**
 * One page of one level of a media share (task 21). `total` counts the
 * entries the account sees (after the filter), never all there are. `letters`
 * are the letters of the jump bar the visible level has entries for, `#`
 * first; the cursors lead to the page after and the page before this one.
 */
final readonly class LevelPage
{
    /**
     * @param  list<LevelEntry>  $entries
     * @param  list<string>  $letters  "A" to "Z" and "#", only those that occur
     */
    public function __construct(
        public array $entries,
        public int $total,
        public ?string $nextCursor,
        public ?string $previousCursor,
        public array $letters,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'entries' => array_map(fn (LevelEntry $entry) => $entry->toArray(), $this->entries),
            'total' => $this->total,
            'next_cursor' => $this->nextCursor,
            'previous_cursor' => $this->previousCursor,
            'letters' => $this->letters,
        ];
    }
}
