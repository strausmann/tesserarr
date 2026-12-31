<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Privacy\EmailNormalizer;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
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
        private readonly Cache $cache,
    ) {}

    /**
     * Whether a job that the queue gives up may be stored in failed_jobs with its payload, which holds the address
     * and the link. Not the mail of a removed account (ADR-0025), not a recovery link that was taken back, and not
     * a job that was taken out of the queue while a worker held it.
     */
    public function mayBeStored(string $payload): bool
    {
        $data = json_decode($payload, true);
        if (is_array($data) && $this->discarded($data['uuid'] ?? null)) {
            return false;
        }
        $mailable = $this->mailable($payload);

        return ! $mailable instanceof EncryptableMail || $mailable->noLongerHolds() === null;
    }

    /** Whether the job was taken out of the queue while a worker held it: the worker may still release it. */
    public function discarded(mixed $uuid): bool
    {
        return is_string($uuid) && $this->cache->has('mail.discarded.'.$uuid);
    }

    /**
     * Why a mail that was taken from a worker has no entry in the audit log yet, once; null otherwise. The worker
     * writes it when the mail did not go out (FailWithoutRetry).
     */
    public function claimOwedEntry(mixed $uuid): ?string
    {
        if (! is_string($uuid) || ! is_string($reason = $this->cache->get('mail.discarded.'.$uuid))) {
            return null;
        }
        $this->cache->put('mail.discarded.'.$uuid, true, now()->addDay());

        return $reason;
    }

    /** @param list<string> $addresses the account's addresses, as stored */
    public function forget(int $accountId, array $addresses): void
    {
        $known = array_map(EmailNormalizer::normalize(...), $addresses);

        $this->drop('account_removed', function (\stdClass $row, bool $failed) use ($accountId, $known, $addresses): bool {
            $mailable = $this->mailable((string) $row->payload);

            return ($mailable !== null && $this->concerns($mailable, $accountId, $known))
                || ($failed && $this->names((string) $row->exception, $addresses));
        });
    }

    /**
     * Takes the recovery links of an account out of the queue: they were
     * addressed before its address changed (ADR-0030). Mail without a link,
     * the notice about the change among it, stays.
     */
    public function forgetRecoveryLinks(int $accountId): void
    {
        $this->drop('email_changed', function (\stdClass $row) use ($accountId): bool {
            $mailable = $this->mailable((string) $row->payload);

            return $mailable instanceof RecoveryInvitationMail && $mailable->accountId === $accountId;
        });
    }

    /**
     * A waiting mail that is taken out says so in the audit log; a failed job has its entry already.
     *
     * A mail to an account that a worker holds right now is neither deleted nor reported: it may be on its way out.
     * The worker judges it before it sends and writes the one entry (ComposesAppMail, FailWithoutRetry). A
     * reservation older than `retry_after` belongs to nobody any more and counts as waiting. A mail without an account
     * (an invitee) is taken from a worker too, so that it is never tried again, but its entry is left to that worker:
     * it may be on its way out as well.
     *
     * @param  callable(\stdClass, bool): bool  $concerns  the row of the queue, and whether it is a failed job
     */
    private function drop(string $reason, callable $concerns): void
    {
        foreach ($this->tables() as [$connection, $table, $failed, $retryAfter]) {
            $db = $this->databases->connection($connection);
            foreach ($db->table($table)->orderBy('id')->cursor() as $row) {
                if (! $concerns($row, $failed)) {
                    continue;
                }
                $mailable = $failed ? null : $this->mailable((string) $row->payload);
                // In the statement that deletes: a worker may take the job between the read and here.
                $stale = now()->getTimestamp() - $retryAfter;
                $waiting = $db->table($table)->where('id', $row->id);
                if (! $failed) {
                    $waiting->where(fn (Builder $job) => $job->whereNull('reserved_at')->orWhere('reserved_at', '<=', $stale));
                }
                $held = false;
                if ($waiting->delete() === 0) {
                    // A worker holds it. A mail to an account stays with that worker.
                    if ($failed || ($mailable->accountId ?? null) !== null || $db->table($table)->where('id', $row->id)->delete() === 0) {
                        continue;
                    }
                    $held = true;
                }
                if (! $failed && ($held || ($row->reserved_at ?? null) !== null)) {
                    // A worker that still holds the job puts it back when the attempt fails: it stays discarded.
                    $uuid = json_decode((string) $row->payload, true)['uuid'] ?? null;
                    if (is_string($uuid)) {
                        $this->cache->put('mail.discarded.'.$uuid, $held ? $reason : true, now()->addDay());
                    }
                }
                if (! $held && $mailable instanceof EncryptableMail) {
                    $mailable->withdrawn($reason);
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
     * @return list<array{?string, string, bool, int}> connection, table, whether it holds failed jobs, retry_after
     */
    private function tables(): array
    {
        $tables = [];
        foreach ((array) $this->config->get('queue.connections') as $queue) {
            if (is_array($queue) && ($queue['driver'] ?? null) === 'database') {
                $connection = is_string($queue['connection'] ?? null) && $queue['connection'] !== '' ? $queue['connection'] : null;
                $table = (string) ($queue['table'] ?? 'jobs');
                // Connections may share a table (the rescans): the shortest reservation is the one of the mail.
                $retryAfter = min((int) ($queue['retry_after'] ?? 90), $tables[$connection.'|'.$table][3] ?? PHP_INT_MAX);
                $tables[$connection.'|'.$table] = [$connection, $table, false, $retryAfter];
            }
        }
        if (str_starts_with((string) $this->config->get('queue.failed.driver'), 'database')) {
            $connection = $this->config->get('queue.failed.database');
            $tables['failed'] = [is_string($connection) && $connection !== '' ? $connection : null, (string) $this->config->get('queue.failed.table'), true, 0];
        }

        return array_values($tables);
    }

    /** @param list<string> $known normalised addresses */
    private function concerns(Mailable $mailable, int $accountId, array $known): bool
    {
        if (($mailable->accountId ?? null) === $accountId) {
            return true;
        }

        foreach ($mailable->to as $recipient) {
            if (in_array(EmailNormalizer::normalize((string) $recipient['address']), $known, true)) {
                return true;
            }
        }

        return false;
    }

    /** The mail a queued or failed job holds; null for any other job, and for a payload that cannot be read. */
    private function mailable(string $payload): ?Mailable
    {
        $data = json_decode($payload, true);
        $command = is_array($data) ? ($data['data']['command'] ?? null) : null;
        if (! is_string($command) || ($data['data']['commandName'] ?? null) !== SendQueuedMailable::class) {
            return null;
        }

        try {
            // Only an encrypted payload is read (every mail of the application is queued encrypted): what reaches
            // unserialize was written with the app key, and the framework unserializes it the same way to send it.
            $job = unserialize((string) $this->encrypter->decrypt($command)); // nosemgrep: php.lang.security.unserialize-use.unserialize-use
        } catch (DecryptException) {
            return null;
        }

        return $job instanceof SendQueuedMailable && $job->mailable instanceof Mailable ? $job->mailable : null;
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
