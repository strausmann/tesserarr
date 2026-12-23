<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support;

/**
 * Tells the child processes of a test which database the test uses.
 *
 * `pest --parallel` gives each worker its own database (`<name>_test_<n>`) and switches the connection
 * of the worker to it in the configuration only. A child (`php artisan …`, the race children of
 * AdvisoryBarrier, the scenarios of tests/Concurrency) boots its own application and reads DB_DATABASE
 * from the environment it inherits, so it would work on the base database while the test works on its
 * own: the child finds none of the test's rows. This sets the variable in every place a child can
 * inherit it from (process environment, $_ENV, $_SERVER).
 *
 * Serial runs: the connection already names the database of the environment; nothing changes.
 */
final class ChildDatabase
{
    public static function export(): void
    {
        $database = config('database.connections.'.config('database.default').'.database');
        if (! is_string($database) || $database === '' || $database === ':memory:') {
            return;
        }

        putenv("DB_DATABASE={$database}");
        $_ENV['DB_DATABASE'] = $database;
        $_SERVER['DB_DATABASE'] = $database;
    }
}
