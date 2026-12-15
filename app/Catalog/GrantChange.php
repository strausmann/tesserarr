<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

/**
 * What a bulk action does with the rules of some folders: open them to one
 * account, open them to everybody (the default grant), or take such a rule
 * away again. A value object; BulkGrantAction applies it.
 */
final readonly class GrantChange
{
    private function __construct(public bool $grant, public ?int $userId) {}

    public static function grantDefault(): self
    {
        return new self(true, null);
    }

    public static function grantUser(int $userId): self
    {
        return new self(true, $userId);
    }

    /** @param int|null $userId null takes the default grant away */
    public static function revoke(?int $userId): self
    {
        return new self(false, $userId);
    }
}
