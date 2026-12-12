<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

use Closure;

/**
 * How long the satellite waits after a failed contact with the central
 * instance (N13): exponential from 1 s, doubling, up to 60 s, with +-25 %
 * jitter so that many satellites that lost the central instance together do
 * not come back in step. The jitter is applied before the cap, so the wait
 * never exceeds 60 s. The caller resets its attempt counter after a success.
 *
 * Pure: the random source is a parameter, so a test fixes it.
 */
final class Backoff
{
    public const MIN_SECONDS = 1;

    public const MAX_SECONDS = 60;

    /** The share of the base wait the jitter may add or take away. */
    public const JITTER = 0.25;

    /**
     * @param  int  $attempt  the number of failed contacts in a row, 1 for the first
     * @param  (Closure(): float)|null  $random  a number from 0 to 1; null takes a random one
     * @return int seconds to wait
     */
    public static function next(int $attempt, ?Closure $random = null): int
    {
        $doublings = max(0, min($attempt - 1, 6));
        $base = min(self::MAX_SECONDS, self::MIN_SECONDS * (2 ** $doublings));

        $unit = $random === null ? mt_rand() / mt_getrandmax() : $random();
        $unit = max(0.0, min(1.0, $unit));
        $jittered = $base * (1 + ($unit * 2 - 1) * self::JITTER);

        return max(self::MIN_SECONDS, min(self::MAX_SECONDS, (int) round($jittered)));
    }
}
