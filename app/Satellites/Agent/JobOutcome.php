<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

/** What a job came to on the satellite: `done` or `failed`, with the result the central instance gets. */
final readonly class JobOutcome
{
    /** @param array<string, mixed> $result */
    private function __construct(public string $status, public array $result) {}

    /** @param array<string, mixed> $result */
    public static function done(array $result = []): self
    {
        return new self('done', $result);
    }

    /** @param array<string, mixed> $details */
    public static function failed(string $error, array $details = []): self
    {
        return new self('failed', ['error' => $error, ...$details]);
    }
}
