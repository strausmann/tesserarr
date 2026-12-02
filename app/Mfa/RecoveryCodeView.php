<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use Illuminate\Contracts\Session\Session;

/**
 * The one look at a new set of recovery codes (Spec 9.3: shown once). The
 * plain codes exist only between the request that made them and the next
 * fetch of `account.recovery-codes.fresh`, which takes them out of the
 * session (an encrypted session, SESSION_ENCRYPT); a reload or Back shows the
 * count only.
 */
final class RecoveryCodeView
{
    private const KEY = 'mfa.recovery_codes.new';

    /** @param  list<string>  $codes */
    public static function offer(Session $session, array $codes): void
    {
        $session->put(self::KEY, $codes);
    }

    /** @return list<string>|null the codes, once; null when there are none to show */
    public static function take(Session $session): ?array
    {
        $codes = $session->pull(self::KEY);

        return is_array($codes) && array_is_list($codes) && $codes !== [] ? array_values(array_filter($codes, 'is_string')) : null;
    }

    public static function waiting(Session $session): bool
    {
        return $session->has(self::KEY);
    }
}
