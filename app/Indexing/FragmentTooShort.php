<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

use RuntimeException;

/** A search fragment shorter than FolderIndex::MIN_SEARCH_FRAGMENT characters. */
final class FragmentTooShort extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A search fragment needs at least '.FolderIndex::MIN_SEARCH_FRAGMENT.' characters.');
    }
}
