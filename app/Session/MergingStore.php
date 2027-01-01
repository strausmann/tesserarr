<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Session;

use Illuminate\Session\Store;

/** The framework's session store, merging on save (MergesOnSave). */
final class MergingStore extends Store
{
    use MergesOnSave;
}
