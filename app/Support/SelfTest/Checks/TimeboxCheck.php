<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use Illuminate\Support\Facades\Hash;

/**
 * A failed sign-in waits for the timebox (config auth.timebox_duration) so the
 * answer time tells nothing about which names exist. That only works when
 * the timebox is longer than one password hash takes on this machine;
 * otherwise a real password check overshoots it and the difference shows.
 * The hash is measured here, with the configured cost; the margin is 50 ms.
 */
final class TimeboxCheck implements Check
{
    public const MARGIN_MS = 50;

    public function id(): string
    {
        return 'timebox';
    }

    public function run(): CheckResult
    {
        $start = hrtime(true);
        Hash::make('selftest');
        $measured = (int) ceil((hrtime(true) - $start) / 1_000_000);
        $timebox = intdiv((int) config('auth.timebox_duration'), 1000);

        $params = ['timebox' => $timebox, 'measured' => $measured, 'margin' => self::MARGIN_MS];

        return $timebox > $measured + self::MARGIN_MS
            ? CheckResult::ok($this->id(), 'ok', $params)
            : CheckResult::warn($this->id(), 'too_short', $params);
    }
}
