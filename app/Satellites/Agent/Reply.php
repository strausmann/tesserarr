<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

/** What the central instance answered one call, or that it did not answer at all. */
final readonly class Reply
{
    /**
     * @param  int  $status  the HTTP status; 0 when no answer came (connection, DNS, timeout)
     * @param  array<array-key, mixed>|null  $json
     */
    public function __construct(
        public int $status,
        public ?array $json = null,
        public ?int $retryAfter = null,
    ) {}

    public static function unreachable(): self
    {
        return new self(0);
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
