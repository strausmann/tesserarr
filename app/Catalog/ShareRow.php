<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use App\MediaShares\ContentKind;
use Illuminate\Support\Carbon;

/**
 * One row of the friend's list of shares (task 21a): the figures of one media
 * share as far as the account sees it, and nothing else. Explicit fields, no
 * model behind them (ADR: response bodies are DTOs).
 *
 * - `folderCount`: the folders directly inside what is shared, "Ordner" in the
 *   interface, never "titles" (counting titles needs the Plex assignment, 0.2.0).
 * - `totalSizeBytes`: the size of the shared subtrees, nested rules counted once.
 * - `scope`: `everyone` when a default grant opens (part of) the share, `only_you`
 *   when only the account's own rules do.
 * - `newSinceLastVisit`: folders first seen after the account's last visit; 0 on the first visit.
 * - `lastChangedAt`: the newest time of a shared folder, null when none is indexed.
 * - `quality`: always null in 0.1.0, there is no reliable source before the Plex assignment (0.2.0).
 * - `plexUrl`: the link "Open in Plex" (task 22c): the whole Plex library the share was made from, at app.plex.tv,
 *   null for a share that was made by hand or whose server's identifier is not known. Built from the identifier of
 *   the server and the key of the library, never from an address of the server.
 */
final readonly class ShareRow
{
    public function __construct(
        public int $id,
        public string $name,
        public ContentKind $contentKind,
        public int $folderCount,
        public int $totalSizeBytes,
        public string $scope,
        public int $newSinceLastVisit,
        public ?Carbon $lastChangedAt,
        public bool $nameMatches = false,
        public ?string $plexUrl = null,
    ) {}

    /** @return array{id: int, name: string, content_kind: string, folder_count: int, total_size_bytes: int, scope: string, new_since_last_visit: int, last_changed_at: string|null, quality: null, plex_url: string|null} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'content_kind' => $this->contentKind->value,
            'folder_count' => $this->folderCount,
            'total_size_bytes' => $this->totalSizeBytes,
            'scope' => $this->scope,
            'new_since_last_visit' => $this->newSinceLastVisit,
            'last_changed_at' => $this->lastChangedAt?->utc()->toIso8601String(),
            'quality' => null,
            'plex_url' => $this->plexUrl,
        ];
    }
}
