<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * A counter of the announcements the central instance made. A page is read at one stamp and subscribes to its channel
 * a moment later; what was announced between the two is lost to it. The page is given the stamp with its props and
 * the stamp again with the answer of the channel authorisation: when they differ, something was announced meanwhile,
 * and the page asks once. When they are equal (the usual case) it asks nothing.
 *
 * The counter is bumped when an announcement is made (before it is queued), so a stamp that moved never hides one
 * that was sent; an announcement that the page then also receives live only costs it one more reload. A counter that
 * is lost with the cache starts again at 0, and the pages ask once.
 */
final class LiveStamp
{
    public const KEY = 'live:stamp';

    /** The events of this namespace that go to the open pages. Checked against the directory by a test. */
    public const EVENTS = [
        ConnectionStatusChanged::class,
        ConnectionTestProgress::class,
        ConnectionTestStepStarted::class,
        SatelliteJobFinished::class,
        SatelliteStatusChanged::class,
    ];

    public static function current(): int
    {
        try {
            return (int) Cache::get(self::KEY, 0);
        } catch (Throwable) {
            return 0;
        }
    }

    public static function bump(): void
    {
        try {
            Cache::add(self::KEY, 0);
            Cache::increment(self::KEY);
        } catch (Throwable) {
            // An announcement is never held up by its counter.
        }
    }
}
