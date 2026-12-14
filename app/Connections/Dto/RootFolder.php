<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Dto;

/**
 * A root folder of Sonarr or Radarr (task 20): where the library lives and how
 * much room is left. `freeSpaceBytes` is null when the service reports none (a
 * folder it cannot reach). Only these two fields exist: what else the service
 * sends is not read, so it cannot travel on to a page or an answer.
 */
final readonly class RootFolder
{
    public function __construct(
        public string $path,
        public ?int $freeSpaceBytes,
    ) {}
}
