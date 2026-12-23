<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Strausmann\JmapClient\SendLedger;

/**
 * Remembers which mails a send has begun for (issue 202): the first attempt
 * sends at once, every later one looks for the mail first (JmapClient). The
 * record is a counter per Message-ID in the cache store of the application
 * (the table `cache` with the default CACHE_STORE=database): it survives a
 * worker that is stopped after the request went out, and `queue:retry`, which
 * starts the count of the queue again. It holds a hash of the Message-ID and a
 * number, never an address or a link, and expires after 30 days (TTL_DAYS).
 *
 * Why not a table of its own: the cache already is a keyed, expiring, atomic
 * counter store of the application, the record is advice and not evidence (a
 * lost record only makes the next attempt send without looking, and the queue's
 * own count of attempts still says "second attempt"), and a new table would
 * need a migration, a prune and a place in every schema list for a few bytes
 * per mail.
 */
final class MailSendLedger implements SendLedger
{
    public const TTL_DAYS = 30;

    /**
     * Hours a failed job is kept (queue:prune-failed): a day less than the note of the ledger. A job fails after its note was
     * made, so one that is kept this long still has its note, and queue:retry looks before it sends.
     */
    public const FAILED_JOBS_KEPT_HOURS = (self::TTL_DAYS - 1) * 24;

    private const PREFIX = 'mail-send:';

    public function __construct(private readonly Repository $cache) {}

    public function begin(string $messageId): int
    {
        $key = self::key($messageId);
        $this->cache->add($key, 0, now()->addDays(self::TTL_DAYS));
        $count = $this->cache->increment($key);

        // A store that cannot count says nothing about earlier attempts: be careful and take it for a later one.
        $earlier = is_int($count) ? $count - 1 : 1;

        // The queue's own count: a mail the queue tries for the second time is a later attempt whatever the record says.
        return max($earlier, SendAttempt::current() - 1);
    }

    public function queuedAt(string $rfc5322): ?int
    {
        return MessageIds::queuedAt($rfc5322);
    }

    /** Removes the records that have expired (the database store keeps an expired row until it is read). */
    public function prune(): int
    {
        if (config('cache.default') !== 'database') {
            return 0;
        }
        $store = (array) config('cache.stores.database');

        return DB::connection($store['connection'] ?? null)->table((string) ($store['table'] ?? 'cache'))
            ->where('key', 'like', config('cache.prefix').self::PREFIX.'%')
            ->where('expiration', '<', time())
            ->delete();
    }

    private static function key(string $messageId): string
    {
        return self::PREFIX.hash('sha256', $messageId);
    }
}
