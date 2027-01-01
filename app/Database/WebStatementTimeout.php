<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database;

/**
 * The time one statement of a web request may take (ADR-0045): PostgreSQL stops it then, also when PHP or the client
 * has given up, and the request answers that it took too long. Below PHP's max_execution_time of 30 s. Command line
 * processes (migrations, restore, queue workers, scheduler, satellite) have no limit.
 */
final class WebStatementTimeout
{
    public const LIMIT = '20s';

    /**
     * The `server_options` of the database connection (config/database.php) for a process of $sapi.
     *
     * @return array<string, string>
     */
    public static function serverOptions(string $sapi): array
    {
        return $sapi === 'cli' ? [] : ['statement_timeout' => self::LIMIT];
    }
}
