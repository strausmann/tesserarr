<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares\Plex;

use App\MediaShares\ContentKind;

/** One library of a Plex server with one row per folder it points at (task 22b). */
final readonly class ProposalLibrary
{
    /**
     * @param  list<ProposalFolder>  $folders
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $type,
        public ContentKind $suggestedKind,
        public array $folders,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'title' => $this->title,
            'type' => $this->type,
            'suggested_kind' => $this->suggestedKind->value,
            'folders' => array_map(fn (ProposalFolder $folder) => $folder->toArray(), $this->folders),
        ];
    }
}
