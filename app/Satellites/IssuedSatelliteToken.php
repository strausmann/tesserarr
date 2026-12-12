<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

/**
 * A freshly registered satellite and its token. The plain text exists only
 * here, to be shown once; the database keeps its SHA-256 hash (Sanctum).
 */
final readonly class IssuedSatelliteToken
{
    public function __construct(
        public Satellite $satellite,
        public string $plainTextToken,
    ) {}
}
