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
 * code and the last error lines, filtered: pg_restore's messages can quote rows
 * and connection data, so only its own error lines stay, without the values they
 * quote. PostgreSQL's
 * own log has the rest.
 */
final class PgRestore implements DatabaseRestorer
{
    private const ERROR_LINES = 3;

    private const MAX_ERROR_LENGTH = 200;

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
        // Untranslated messages: the filter below reads pg_restore's own prefixes.
        $environment = ['LC_ALL' => 'C'] + (new PgDump($this->connection))->environment();
        $process = new Process($command, null, $environment, null, $this->timeoutSeconds);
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
            throw new RestoreFailed(
                sprintf('pg_restore exited with code %s', var_export($process->getExitCode(), true)),
                $this->errorLines($process->getErrorOutput()),
            );
        }
    }

    /**
     * pg_restore's own error lines. DETAIL, CONTEXT, HINT and "Command was"
     * lines quote the database and are left out.
     *
     * @return list<string>
     */
    private function errorLines(string $stderr): array
    {
        $lines = preg_grep('/^pg_restore: (error|warning):/', explode("\n", mb_scrub($stderr))) ?: [];

        return array_map($this->filtered(...), array_slice(array_values($lines), -self::ERROR_LINES));
    }

    private function filtered(string $line): string
    {
        $password = (string) ($this->connection['password'] ?? '');
        if ($password !== '') {
            $line = str_replace($password, '***', $line);
        }
        $line = (string) preg_replace(
            [
                '~\b(postgres(?:ql)?://)\S+~i',
                '~\b(host|hostaddr|user|password|dbname)=\S+~',
                '~\((?:\d{1,3}(?:\.\d{1,3}){3}|[0-9a-f]*:[0-9a-f:]+)\)~i',
                '~(?<!\p{L})\'[^\']*(?:\'|$)~u',
            ],
            ['$1…', '$1=…', '(…)', '\'…\''],
            trim($line),
        );
        // A quoted text stays only where it names an object of the database.
        $line = (string) preg_replace_callback(
            '~(\b(?:table|relation|constraint|column|type|database|schema|index|sequence|function|extension)\s+)?"[^"]*(?:"|$)~u',
            static fn (array $match): string => ($match[1] ?? '') !== '' ? $match[0] : '"…"',
            $line,
        );

        return mb_strimwidth($line, 0, self::MAX_ERROR_LENGTH, '…');
    }
}
