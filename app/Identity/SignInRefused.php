<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use RuntimeException;

/** SignInGate did not let a checked way in. */
final class SignInRefused extends RuntimeException
{
    /** The account is locked or gone. */
    public const LOCKED = 'locked';

    /** The way was switched off by a recovery, or is gone. */
    public const DISABLED = 'disabled';

    /** A lock, a reset or a new password came between the check and the session. */
    public const CHANGED = 'changed';

    public function __construct(public readonly string $reason)
    {
        parent::__construct("Sign-in refused: {$reason}.");
    }
}
