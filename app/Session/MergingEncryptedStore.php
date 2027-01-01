<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Session;

use Illuminate\Session\EncryptedStore;

/** The framework's encrypted session store, merging on save (MergesOnSave). */
final class MergingEncryptedStore extends EncryptedStore
{
    use MergesOnSave;
}
