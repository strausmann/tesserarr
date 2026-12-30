<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Privacy\EmailNormalizer;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;

/**
 * Takes the mail of a removed account out of the queue (ADR-0025): every
 * queued or failed mail that is for the account (ComposesAppMail::$accountId)
 * or goes to one of its addresses, and every failed job whose exception text
 * names one. The payload is encrypted (ShouldBeEncrypted); a payload this
 * installation cannot read any more names nobody to it and is left to the
 * pruning of failed_jobs.
 */
final class MailQueuePurge
{
    public function __construct(
        private readonly ConnectionResolverInterface $databases,
        private readonly Repository $config,
        private readonly Encrypter $encrypter,
    ) {}

    /** @param list<string> $addresses the account's addresses, as stored */
    public function forget(int $accountId, array $addresses): void
    {
        $known = array_map(EmailNormalizer::normalize(...), $addresses);

        foreach ($this->tables() as [$connection, $table, $failed]) {
            $db = $this->databases->connection($connection);
            foreach ($db->table($table)->orderBy('id')->cursor() as $row) {
                if ($this->concerns((string) $row->payload, $accountId, $known) || ($failed && $this->names((string) $row->exception, $addresses))) {
                    $db->table($table)->where('id', $row->id)->delete();
                }
            }
        }
    }

    /**
     * Drops every queued or failed mail and notification of $db, the database a
     * restore brought back (ADR-0034): their links are void there, and a failed
     * one could be retried. The tables are those of the configuration, the
     * database is the given one. Returns how many.
     */
    public function discardAll(Connection $db): int
    {
        $count = 0;
        foreach ($this->tables() as [, $table, $failed]) {
            if (! $db->getSchemaBuilder()->hasTable($table)) {
                continue;
            }
            foreach ($db->table($table)->orderBy('id')->cursor() as $row) {
                $data = json_decode((string) $row->payload, true);
                if (in_array(is_array($data) ? ($data['data']['commandName'] ?? null) : null, [SendQueuedMailable::class, SendQueuedNotifications::class], true)) {
                    $count += $db->table($table)->where('id', $row->id)->delete();
                }
            }
        }

        return $count;
    }

    /**
     * Where the queue keeps its jobs, as configured (DB_QUEUE_CONNECTION, DB_QUEUE_TABLE, the store of failed jobs);
     * a null connection is the default one.
     *
     * @return list<array{?string, string, bool}> connection, table, whether it holds failed jobs
     */
    private function tables(): array
    {
        $tables = [];
        foreach ((array) $this->config->get('queue.connections') as $queue) {
            if (is_array($queue) && ($queue['driver'] ?? null) === 'database') {
                $connection = is_string($queue['connection'] ?? null) && $queue['connection'] !== '' ? $queue['connection'] : null;
                $table = (string) ($queue['table'] ?? 'jobs');
                $tables[$connection.'|'.$table] = [$connection, $table, false];
            }
        }
        if (str_starts_with((string) $this->config->get('queue.failed.driver'), 'database')) {
            $connection = $this->config->get('queue.failed.database');
            $tables['failed'] = [is_string($connection) && $connection !== '' ? $connection : null, (string) $this->config->get('queue.failed.table'), true];
        }

        return array_values($tables);
    }

    /** @param list<string> $known normalised addresses */
    private function concerns(string $payload, int $accountId, array $known): bool
    {
        $data = json_decode($payload, true);
        $command = is_array($data) ? ($data['data']['command'] ?? null) : null;
        if (! is_string($command) || ($data['data']['commandName'] ?? null) !== SendQueuedMailable::class) {
            return false;
        }

        try {
            // Only an encrypted payload is read (every mail of the application is queued encrypted): what reaches
            // unserialize was written with the app key, and the framework unserializes it the same way to send it.
            $job = unserialize((string) $this->encrypter->decrypt($command)); // nosemgrep: php.lang.security.unserialize-use.unserialize-use
        } catch (DecryptException) {
            return false;
        }
        if (! $job instanceof SendQueuedMailable) {
            return false;
        }
        $mailable = $job->mailable;
        if (($mailable->accountId ?? null) === $accountId) {
            return true;
        }

        if (! $mailable instanceof Mailable) {
            return false;
        }
        foreach ($mailable->to as $recipient) {
            if (in_array(EmailNormalizer::normalize((string) $recipient['address']), $known, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $addresses */
    private function names(string $text, array $addresses): bool
    {
        foreach ($addresses as $address) {
            if (mb_stripos($text, $address) !== false) {
                return true;
            }
        }

        return false;
    }
}
