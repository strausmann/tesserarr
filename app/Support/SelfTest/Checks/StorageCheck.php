<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;

/**
 * The directories the application writes to (logs, cache, sessions, compiled
 * views) are there and writable by this process. The answer names the
 * directory relative to the application, never the full path.
 */
final class StorageCheck implements Check
{
    public function id(): string
    {
        return 'storage';
    }

    public function run(): CheckResult
    {
        /** @var list<string> $paths */
        $paths = (array) config('tesserarr.selftest.writable_paths');
        foreach ($paths as $path) {
            if (! is_dir($path) || ! is_writable($path)) {
                $relative = str_starts_with($path, base_path().DIRECTORY_SEPARATOR)
                    ? substr($path, strlen(base_path()) + 1)
                    : basename($path);

                return CheckResult::fail($this->id(), 'not_writable', ['path' => $relative]);
            }
        }

        return CheckResult::ok($this->id());
    }
}
