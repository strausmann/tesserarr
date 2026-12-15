<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

/**
 * Which pages may open a socket to Reverb (task 22): the hosts the operator named, else the host of the application
 * URL, and "*" only when there is neither. A private channel still needs the signed-in session; this keeps a foreign
 * page from even trying.
 */
final class AllowedOrigins
{
    /**
     * @return list<string>
     */
    public static function from(?string $named, ?string $appUrl): array
    {
        $list = $named ?? (parse_url((string) $appUrl, PHP_URL_HOST) ?: '*');

        return array_values(array_filter(array_map('trim', explode(',', (string) $list)), static fn (string $host): bool => $host !== ''));
    }
}
