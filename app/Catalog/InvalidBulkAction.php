<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use RuntimeException;

/** A bulk action that is refused as a whole, nothing of it done. `reason` is a stable code for the answer. */
final class InvalidBulkAction extends RuntimeException
{
    public const EMPTY = 'no_paths';

    public const TOO_MANY = 'too_many_paths';

    public const INVALID_PATH = 'invalid_path';

    public const UNKNOWN_PATH = 'unknown_path';

    public const UNKNOWN_USER = 'unknown_user';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
