<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Plex;

use Carbon\CarbonImmutable;

/**
 * A PIN plex.tv issued for one sign-in (task 14): its id, the code the
 * person approves at plex.tv, the address of that approval page and the
 * moment plex.tv says it runs out. The code is a one-time secret of this
 * sign-in; it is held in the session of the browser that started it.
 */
final readonly class PlexPin
{
    public function __construct(
        public int $id,
        #[\SensitiveParameter] public string $code,
        public string $authUrl,
        public CarbonImmutable $expiresAt,
    ) {}
}
