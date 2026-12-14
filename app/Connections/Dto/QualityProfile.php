<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Dto;

/** A quality profile of Sonarr or Radarr (task 20): its id and its name, nothing else of what the service sends. */
final readonly class QualityProfile
{
    public function __construct(
        public int $id,
        public string $name,
    ) {}
}
