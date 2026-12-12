<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Privacy;

use RuntimeException;

/**
 * The account has a PGP key that no longer encrypts (expired or revoked
 * since it was stored): the confirmation link would fail in the queue where
 * nobody sees it, so it is not sent (task 10a). $reason is one of
 * InvalidRecipientKey::REASONS; the message tells the owner, or the operator
 * acting for the account, what to do.
 */
final class EmailKeyUnusable extends RuntimeException
{
    public function __construct(public readonly string $reason, bool $own)
    {
        parent::__construct(__($own ? 'account.email.key_unusable.own' : 'account.email.key_unusable.other'));
    }
}
