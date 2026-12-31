<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Privacy;

use RuntimeException;

/** A key check of the account that asks runs already (KeyCheck): nothing is reserved and nothing is sent. */
final class EmailKeyCheckRunning extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('account.email.check_running'));
    }
}
