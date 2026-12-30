<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Backup;

use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\Process;

/**
 * pg_restore for the custom-format files of PgDump, with the same environment
 * (password and TLS settings, never as arguments). A failure reports the exit
 * code only: pg_restore's messages can quote rows of the database. PostgreSQL's
 * own log has the details.
 */
final class PgRestore implements DatabaseRestorer
{
    /**
     * @param  array<string, mixed>  $connection  the connection's configuration (Connection::getConfig())
     */
    public function __construct(
        private readonly array $connection,
        private readonly string $binary = 'pg_restore',
        private readonly int $timeoutSeconds = 3600,
    ) {}

    public function verify(string $path): void
    {
        $this->run([$this->binary, '--list', $path]);
    }

    public function restore(string $path, string $database): void
    {
        $this->run($this->command($path, $database));
    }

    /**
     * @return list<string>
     */
    public function command(string $path, string $database): array
    {
        return [
            $this->binary,
            '--no-password',
            '--exit-on-error',
            '--host='.(string) ($this->connection['host'] ?? '127.0.0.1'),
            '--port='.(string) ($this->connection['port'] ?? 5432),
            '--username='.(string) ($this->connection['username'] ?? ''),
            '--dbname='.$database,
            $path,
        ];
    }

    /**
     * @param  list<string>  $command
     */
    private function run(array $command): void
    {
        $process = new Process($command, null, (new PgDump($this->connection))->environment(), null, $this->timeoutSeconds);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new RestoreFailed(sprintf('pg_restore timed out after %d s', $this->timeoutSeconds));
        } catch (ProcessSignaledException $signaled) {
            throw new RestoreFailed(sprintf('pg_restore was terminated by signal %d', $signaled->getSignal()));
        } catch (ProcessRuntimeException) {
            throw new RestoreFailed('pg_restore could not be run');
        }

        if (! $process->isSuccessful()) {
            throw new RestoreFailed(sprintf('pg_restore exited with code %s', var_export($process->getExitCode(), true)));
        }
    }
}
