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
 * InvalidRecipientKey::REASONS, or `changed` when the key was replaced over
 * and over while the request checked it; the message tells the owner, or the
 * operator acting for the account, what to do.
 */
final class EmailKeyUnusable extends RuntimeException
{
    public function __construct(public readonly string $reason, bool $own)
    {
        parent::__construct(__(match (true) {
            $reason === 'changed' => 'account.email.key_changed',
            $reason === 'held' => 'account.email.key_held',
            $own => 'account.email.key_unusable.own',
            default => 'account.email.key_unusable.other',
        }));
    }
}
