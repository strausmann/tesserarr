<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Console\Support\TerminalText;
use App\MediaShares\MediaShare;

/** Commands that act on one media share find it by name or id, and name it with terminal-safe text. */
trait FindsMediaShares
{
    private function findShare(string $name): ?MediaShare
    {
        $query = MediaShare::query();
        if (ctype_digit($name)) {
            $query->whereKey((int) $name);
        } else {
            $query->whereRaw('lower(name) = ?', [mb_strtolower($name)]);
        }

        $share = $query->first();
        if ($share === null) {
            $this->error(sprintf('No media share "%s".', TerminalText::safe($name)));
        }

        return $share;
    }
}
