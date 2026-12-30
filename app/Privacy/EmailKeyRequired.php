<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Privacy;

use RuntimeException;

/**
 * This instance sends no mail without a PGP key (`mail.without_key`), and the
 * account has none: the confirmation link could only go out unencrypted, so
 * the address is not asked for. The message tells the owner, or the operator
 * acting for the account, what to do.
 */
final class EmailKeyRequired extends RuntimeException
{
    public function __construct(bool $own)
    {
        parent::__construct(__($own ? 'account.email.key_required.own' : 'account.email.key_required.other'));
    }
}
