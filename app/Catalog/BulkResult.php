<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

/** What a bulk action changed: `changed` rules written or removed, `unchanged` already as asked. */
final readonly class BulkResult
{
    public function __construct(public int $changed, public int $unchanged) {}

    /** @return array{changed: int, unchanged: int} */
    public function toArray(): array
    {
        return ['changed' => $this->changed, 'unchanged' => $this->unchanged];
    }
}
