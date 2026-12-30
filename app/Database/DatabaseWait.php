<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database;

use App\Database\Backup\DatabaseSwap;
use Closure;
use Throwable;

/**
 * Waits for the database server before a command writes anything. A restart
 * that ignores depends_on (a stack manager, a host reboot) starts the commands
 * while PostgreSQL is still starting.
 *
 * The limit is 60 seconds: a restart of PostgreSQL takes a few seconds and a
 * crash recovery of a database of this size well under a minute. What takes
 * longer is a fault the operator has to see.
 */
final class DatabaseWait
{
    public const SECONDS = 60;

    public function __construct(private readonly DatabaseSwap $server) {}

    /**
     * Returns once the server answers.
     *
     * @param  Closure(string): void  $report  told each new state the server is in
     *
     * @throws DatabaseUnavailable at once when waiting does not help, else when the time is up
     */
    public function until(int $seconds, Closure $report): void
    {
        $deadline = microtime(true) + max(0, $seconds);
        $said = null;
        while (true) {
            try {
                $this->server->ping();

                return;
            } catch (Throwable $failure) {
                $state = DatabaseFailure::transient($failure);
                if ($state === null) {
                    throw new DatabaseUnavailable('The database cannot be used: '.DatabaseFailure::reason($failure));
                }
                if (microtime(true) >= $deadline) {
                    throw new DatabaseUnavailable(sprintf('The database did not become available within %d seconds: %s', $seconds, $state));
                }
                if ($state !== $said) {
                    $report($state);
                    $said = $state;
                }
                usleep(500_000);
            }
        }
    }
}
