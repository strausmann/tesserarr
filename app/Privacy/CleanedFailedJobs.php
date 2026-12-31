<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Privacy;

use Closure;
use DateTimeInterface;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\Failed\PrunableFailedJobProvider;
use Throwable;

/**
 * The store of failed jobs, whichever driver is configured, with the exception
 * cleaned as in the log before it is kept (RedactEmailsProcessor::describe): the
 * message of a database error carries the statement with its values, and the
 * store is plain text. A job that must not be kept ($mayBeStored: a mail for
 * nobody any more, MailQueuePurge) is not stored at all. Everything else goes
 * to the driver unchanged.
 */
final class CleanedFailedJobs implements CountableFailedJobProvider, FailedJobProviderInterface, PrunableFailedJobProvider
{
    /** @param  Closure(string): bool  $mayBeStored  takes the payload */
    public function __construct(private readonly FailedJobProviderInterface $store, private readonly Closure $mayBeStored) {}

    /**
     * @param  string  $connection
     * @param  string  $queue
     * @param  string  $payload
     * @param  Throwable  $exception
     * @return string|int|null
     */
    public function log($connection, $queue, $payload, $exception)
    {
        // In doubt it is stored: the store is what an operator has to look into a failure.
        if (rescue(fn () => ($this->mayBeStored)($payload), true) === false) {
            return null;
        }

        // The drivers only turn what they get into a string.
        // @phpstan-ignore argument.type (every driver casts it to a string)
        return $this->store->log($connection, $queue, $payload, RedactEmailsProcessor::describe($exception));
    }

    public function ids($queue = null)
    {
        return $this->store->ids($queue);
    }

    public function all()
    {
        return $this->store->all();
    }

    public function find($id)
    {
        return $this->store->find($id);
    }

    public function forget($id)
    {
        return $this->store->forget($id);
    }

    /**
     * The drivers of the framework take a queue as well (queue:flush --queue).
     *
     * @param  int|null  $hours
     * @param  string|null  $queue
     */
    public function flush($hours = null, $queue = null)
    {
        // @phpstan-ignore arguments.count (the database driver takes the queue, the interface does not name it)
        $this->store->flush($hours, $queue);
    }

    public function count($connection = null, $queue = null)
    {
        return $this->store instanceof CountableFailedJobProvider ? $this->store->count($connection, $queue) : count($this->store->all());
    }

    public function prune(DateTimeInterface $before)
    {
        return $this->store instanceof PrunableFailedJobProvider ? $this->store->prune($before) : 0;
    }
}
