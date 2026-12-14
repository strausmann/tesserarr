<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Plex;

/**
 * One library of a Plex server (task 19): the section's key and title, its
 * type and the folders it points at. The id is `connection_id:key`: two
 * servers both have a section "1", so the key alone says nothing.
 */
final readonly class PlexLibrary
{
    /**
     * @param  list<string>  $locations
     */
    public function __construct(
        public int $connectionId,
        public string $key,
        public string $title,
        public string $type,
        public array $locations,
    ) {}

    public function id(): string
    {
        return $this->connectionId.':'.$this->key;
    }
}
