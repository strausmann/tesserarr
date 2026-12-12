<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

/**
 * The marker the container HEALTHCHECK reads (N13): the satellite listens on
 * no port, so "healthy" is a file. Written after every answered heartbeat,
 * removed when one fails; the check also looks at its age, so a stuck process
 * does not stay healthy on an old file.
 */
final class HealthFile
{
    public function __construct(private readonly string $path) {}

    public function mark(): void
    {
        // A failure to write must not stop the satellite; the container just reports unhealthy.
        @file_put_contents($this->path, (string) time());
    }

    public function clear(): void
    {
        if (is_file($this->path)) {
            // The path is a constant of config/tesserarr.php, never request or job input.
            @unlink($this->path); // nosemgrep: php.lang.security.unlink-use.unlink-use
        }
    }
}
