<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

/**
 * A folder the search of the catalogue found: the share it is in, its path and name. The size is there only for a
 * folder the account sees in full; a folder on the way to a rule is shown by its name and says nothing more.
 */
final readonly class CatalogHit
{
    public function __construct(
        public int $shareId,
        public string $shareName,
        public string $path,
        public string $name,
        public ?int $sizeBytes,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'share_id' => $this->shareId,
            'share_name' => $this->shareName,
            'path' => $this->path,
            'name' => $this->name,
            'size_bytes' => $this->sizeBytes,
        ];
    }
}
