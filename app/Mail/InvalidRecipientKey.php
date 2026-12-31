<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use InvalidArgumentException;

/**
 * A public key that cannot be used to encrypt mail. $reason is one of the
 * REASONS; the message never quotes the key (it holds the address).
 */
final class InvalidRecipientKey extends InvalidArgumentException
{
    public const REASONS = ['unreadable', 'private_key', 'multiple_keys', 'no_encryption_key', 'expired', 'revoked', 'too_large', 'too_costly', 'busy', 'running'];

    public function __construct(public readonly string $reason)
    {
        parent::__construct("The public key cannot be used for encryption ({$reason}).");
    }
}
