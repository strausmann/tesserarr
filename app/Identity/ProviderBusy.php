<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use RuntimeException;
use Throwable;

/** No place came free to ask a sign-in provider (ProviderSlots): nothing was sent. */
final class ProviderBusy extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Too many requests wait for sign-in providers already.');
    }

    /** Whether a failed sign-in came to this: the libraries and the flows wrap what their client throws. */
    public static function caused(Throwable $failure): bool
    {
        for ($e = $failure; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof self) {
                return true;
            }
        }

        return false;
    }
}
