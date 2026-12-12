<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Header;

/**
 * The header names of one portal (Forward-Auth design, "Kopfzeilen je
 * Portal"). $subject is the header that names the person; $stable says
 * whether the portal keeps it unchanged for the life of the account (an id
 * or the OIDC `sub`) or lets it change with a rename (a user name, an
 * address). $name and $email are optional.
 *
 * There is no role header on purpose: roles live in Tesserarr (Spec 9.4).
 */
final readonly class HeaderPreset
{
    public function __construct(
        public string $key,
        public string $label,
        public string $subject,
        public bool $stable,
        public ?string $name = null,
        public ?string $email = null,
    ) {}
}
