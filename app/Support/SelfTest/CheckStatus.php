<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest;

/** What a check found. The order is the order of severity. */
enum CheckStatus: string
{
    case Ok = 'ok';
    case Warn = 'warn';
    case Fail = 'fail';

    public function severity(): int
    {
        return match ($this) {
            self::Ok => 0,
            self::Warn => 1,
            self::Fail => 2,
        };
    }

    /** The worst of $statuses; Ok for none. */
    public static function worst(self ...$statuses): self
    {
        $worst = self::Ok;
        foreach ($statuses as $status) {
            if ($status->severity() > $worst->severity()) {
                $worst = $status;
            }
        }

        return $worst;
    }
}
