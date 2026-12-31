<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use App\Models\User;
use SensitiveParameter;

/**
 * Where the holder of an account was reached before a recovery link was used:
 * the confirmed address and the PGP key of then, not of whoever used the link.
 */
final readonly class RecoveryHolder
{
    private function __construct(
        public ?string $address,
        #[SensitiveParameter] public ?string $pgpKey,
    ) {}

    public static function of(User $user): self
    {
        return new self($user->confirmedEmail(), $user->pgp_public_key);
    }
}
