<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use InvalidArgumentException;

/** A page cursor that does not decode, or belongs to another sort order. Never carries its content. */
final class InvalidCursor extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('The cursor is not valid for this list.');
    }
}
