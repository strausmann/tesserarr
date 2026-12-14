<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Dto;

/** A tag of Sonarr, Radarr or Prowlarr (task 20): its id and its label, nothing else of what the service sends. */
final readonly class Tag
{
    public function __construct(
        public int $id,
        public string $label,
    ) {}
}
