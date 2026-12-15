<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use RuntimeException;

/**
 * The folder asked for is not one the account sees. A folder that does not
 * exist and one that is hidden are the same case on purpose: the answer must
 * not tell which folders there are. Never carries the path.
 */
final class FolderNotVisible extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The folder is not visible to this account.');
    }
}
