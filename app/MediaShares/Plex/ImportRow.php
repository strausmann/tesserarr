<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares\Plex;

use App\MediaShares\ContentKind;

/** One ticked row of the import: the library, the folder in Plex, the folder here, the name and the kind. */
final readonly class ImportRow
{
    public function __construct(
        public string $sectionKey,
        public string $plexPath,
        public string $localPath,
        public string $name,
        public ContentKind $kind,
    ) {}
}
