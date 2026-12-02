<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use Carbon\CarbonImmutable;

/**
 * Reads what the verified ID token of this sign-in says about a second
 * factor (Spec 9.3, task 13). Only the claims of that token count, never the
 * userinfo endpoint and never an earlier sign-in.
 *
 * - `auth_time` missing, not an integer, older than max_age plus the leeway,
 *   or further in the future than the leeway: Stale (the provider did not
 *   authenticate the person within max_age, whatever amr says).
 * - `amr` (RFC 8176) a list of strings with `mfa`, or with at least one
 *   knowledge factor (pwd, kba, pin) and at least one possession factor
 *   (otp, hwk, swk, sms, tel, fido, rsa, totp, hotp): Proven.
 * - Anything else, a missing or malformed amr included: NotProven.
 */
final class AmrEvaluator
{
    private const KNOWLEDGE = ['pwd', 'kba', 'pin'];

    private const POSSESSION = ['otp', 'hwk', 'swk', 'sms', 'tel', 'fido', 'rsa', 'totp', 'hotp'];

    /** @param  array<string, mixed>  $claims */
    public function evaluate(array $claims, int $maxAgeSeconds, CarbonImmutable $now, int $leewaySeconds = 60): MfaEvidence
    {
        $authTime = $claims['auth_time'] ?? null;
        if (! is_int($authTime)
            || $now->getTimestamp() - $authTime > $maxAgeSeconds + $leewaySeconds
            || $authTime - $now->getTimestamp() > $leewaySeconds) {
            return MfaEvidence::Stale;
        }

        $amr = $claims['amr'] ?? null;
        if (! is_array($amr) || ! array_is_list($amr)) {
            return MfaEvidence::NotProven;
        }
        $values = array_values(array_filter($amr, is_string(...)));

        if (in_array('mfa', $values, true)
            || (array_intersect(self::KNOWLEDGE, $values) !== [] && array_intersect(self::POSSESSION, $values) !== [])) {
            return MfaEvidence::Proven;
        }

        return MfaEvidence::NotProven;
    }
}
