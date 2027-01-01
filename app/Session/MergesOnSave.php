<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Session;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * A session store that does not write its whole copy back at the end of a request (ADR-0043):
 *
 * - save() reads the stored session again and merges what this request changed into it (SessionMerge). A request
 *   that changed nothing writes the stored data back as it is, for the lifetime.
 * - A session that ended while the request ran (signed out, invalidated, new id, deleted) is not written again, and
 *   StartSession then sends no cookie for it (hasEnded()). A new session, which was never stored, is told apart by
 *   what was read at the start.
 * - A change of the id takes over what was stored meanwhile, and writes nothing when the old session had ended.
 *
 * Sessions are JSON (`session.serialization`, config/session.php): the merge never unserializes stored data.
 *
 * The sessions table is written only while the row still carries what was read (DatabaseSessionHandler), and read
 * again otherwise, for at most WAIT_SECONDS: no lock, and nothing is overwritten or brought back.
 *
 * A cache based handler has no such write. It takes a short lock around read and write, waiting at most
 * WAIT_SECONDS. Without the lock a request that changed nothing writes nothing, and one that did merges all the
 * same; a session that ended is then recognised by a note in the cache that every destroy leaves, so the lock is
 * never what keeps an ended session ended.
 */
trait MergesOnSave
{
    private const LOCK_SECONDS = 5;

    private const WAIT_SECONDS = 1;

    /** How long a request that arrives with the id of a destroyed session is answered without a cookie. */
    private const LATE_SECONDS = 60;

    /** @var array<array-key, mixed> what was stored when this request last read or wrote it */
    private array $base = [];

    /** The id whose stored data this request carries; null for a session that was never read from storage. */
    private ?string $origin = null;

    /** An id that was destroyed just before this request came with it. */
    private ?string $late = null;

    /** The request carries data of a session somebody else ended. */
    private bool $orphaned = false;

    private bool $ended = false;

    /** The stored CSRF token is another one than this request worked with. */
    private bool $tokenReplaced = false;

    public function save()
    {
        $this->ageFlashData();

        $this->prepareErrorBagForSerialization();

        $this->persist();

        $this->started = false;
    }

    /** True when the last save() wrote nothing because the session is over: its cookie must not be sent. */
    public function hasEnded(): bool
    {
        return $this->ended;
    }

    /** True when the last save() kept a CSRF token another request set: this request's token cookie is old. */
    public function tokenReplaced(): bool
    {
        return $this->tokenReplaced;
    }

    public function flush()
    {
        parent::flush();

        // Nothing is carried over: what comes now is written as it is.
        $this->origin = null;
        $this->orphaned = false;
    }

    public function migrate($destroy = false)
    {
        $old = $this->getId();
        $carries = $this->origin === $old;
        if (! $carries && ! $destroy) {
            return parent::migrate($destroy);
        }

        if ($this->handler instanceof DatabaseSessionHandler) {
            if ($carries) {
                $this->takeFromTable($this->handler, $old, (bool) $destroy);
            }
            if ($destroy) {
                $this->noteEnded($old);
            }
            parent::migrate($destroy);
        } else {
            $this->underLock($old, function () use ($old, $carries, $destroy): void {
                if ($carries) {
                    $stored = $this->stored($old);
                    if ($stored === '') {
                        $this->orphaned = true;
                    } else {
                        $this->takeOver($this->decode($stored));
                    }
                }
                if ($destroy) {
                    $this->noteEnded($old);
                }
                parent::migrate($destroy);
            });
        }
        $this->origin = null;

        return true;
    }

    /** @return array<array-key, mixed> */
    protected function readFromHandler()
    {
        $data = parent::readFromHandler();

        $id = (string) $this->getId();
        $this->base = $data;
        $this->origin = $data === [] ? null : $id;
        $this->orphaned = false;
        $this->ended = false;
        $this->tokenReplaced = false;
        $this->late = null;
        $since = $data === [] ? $this->endedSince($id) : PHP_INT_MAX;
        if ($since <= self::LATE_SECONDS) {
            $this->late = $id;
        } elseif ($since !== PHP_INT_MAX) {
            // A destroyed id is not taken up again: its note would end the new session with it.
            $this->setExists(false);
            $this->setId(null);
        }

        return $data;
    }

    private function persist(): void
    {
        $id = (string) $this->getId();
        $mine = $this->normalised($this->attributes);
        $this->tokenReplaced = false;
        $this->ended = $this->orphaned || $this->late === $id;
        if ($this->ended) {
            return;
        }

        if ($this->origin !== $id) {
            $this->handler->write($id, $this->encode($mine));
            $this->origin = $id;
        } elseif ($this->handler instanceof DatabaseSessionHandler) {
            $this->writeToTable($this->handler, $id, $mine);
        } else {
            $this->underLock($id, function (bool $locked) use ($id, $mine): void {
                // Unlocked, a request with nothing of its own could only undo what another one writes right now.
                if (! $locked && SessionMerge::same($this->base, $mine)) {
                    return;
                }
                $stored = $this->stored($id);
                if ($stored === '') {
                    $this->ended = true;

                    return;
                }
                $this->handler->write($id, $this->merged($stored, $mine));
                $this->dropIfEnded($id);
            });
        }
        // This request's view, not the merged one: a later save() must not undo what others stored.
        $this->base = $mine;
    }

    /** @param  array<array-key, mixed>  $mine */
    private function writeToTable(DatabaseSessionHandler $handler, string $id, array $mine): void
    {
        $until = $this->deadline();
        do {
            $stored = $this->stored($id);
            if ($stored === '') {
                $this->ended = true;

                return;
            }
            if ($handler->replace($id, $stored, $this->merged($stored, $mine))) {
                return;
            }
        } while (hrtime(true) < $until);

        report(new RuntimeException('A session kept changing while it was saved; this request\'s changes are not stored.'));
    }

    /** The same takeover as under a lock: a row that changed before it could be deleted is read again. */
    private function takeFromTable(DatabaseSessionHandler $handler, string $id, bool $destroy): void
    {
        $until = $this->deadline();
        do {
            $stored = $this->stored($id);
            if ($stored === '') {
                $this->orphaned = true;

                return;
            }
            $this->takeOver($this->decode($stored));
        } while ($destroy && ! $handler->destroyUnchanged($id, $stored) && hrtime(true) < $until);
    }

    /**
     * What to store over $stored: as it is when this request changed nothing, which only keeps the session alive.
     *
     * @param  array<array-key, mixed>  $mine
     */
    private function merged(string $stored, array $mine): string
    {
        $theirs = $this->decode($stored);
        $this->tokenReplaced = isset($theirs['_token']) && $theirs['_token'] !== ($mine['_token'] ?? null)
            && ($mine['_token'] ?? null) === ($this->base['_token'] ?? null);

        if (SessionMerge::same($this->base, $mine)) {
            return $stored;
        }

        return $this->encode($theirs === [] ? $mine : SessionMerge::merge($this->base, $mine, $theirs));
    }

    /**
     * Before a change of the id: what others stored since the request read the session goes along. A message they
     * flashed for the next request stays for that one: this request still ages its flash data before it saves.
     *
     * @param  array<array-key, mixed>  $theirs
     */
    private function takeOver(array $theirs): void
    {
        if ($theirs === [] || SessionMerge::same($this->base, $theirs)) {
            return;
        }
        // The error bag is an object in a running request; it is this request's own.
        $errors = Arr::only($this->attributes, ['errors']);
        $mine = $this->normalised(Arr::except($this->attributes, ['errors']));
        $merged = SessionMerge::merge(Arr::except($this->base, ['errors']), $mine, Arr::except($theirs, ['errors']));
        $inherited = array_values(array_diff((array) Arr::get($theirs, '_flash.old', []), (array) Arr::get($this->base, '_flash.old', [])));
        if ($inherited !== []) {
            Arr::set($merged, '_flash.old', array_values(array_diff((array) Arr::get($merged, '_flash.old', []), $inherited)));
            Arr::set($merged, '_flash.new', array_values(array_unique([...(array) Arr::get($merged, '_flash.new', []), ...$inherited])));
        }
        $this->attributes = $merged + $errors;
        $this->base = $theirs;
    }

    private function stored(string $id): string
    {
        return (string) $this->handler->read($id);
    }

    /** @return array<array-key, mixed> */
    private function decode(string $stored): array
    {
        $data = json_decode($this->prepareForUnserialize($stored), true);

        return is_array($data) ? $data : [];
    }

    /** @param  array<array-key, mixed>  $data */
    private function encode(array $data): string
    {
        return $this->prepareForStorage((string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * $data as a later read would give it back, so that it compares with what was read.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function normalised(array $data): array
    {
        return (array) json_decode((string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE), true);
    }

    private function deadline(): int
    {
        return hrtime(true) + self::WAIT_SECONDS * 1_000_000_000;
    }

    /** @param  Closure(bool): void  $work told whether it holds the lock */
    private function underLock(string $id, Closure $work): void
    {
        $lock = null;
        try {
            $candidate = Cache::lock('session.write.'.hash('sha256', $id), self::LOCK_SECONDS);
            $until = $this->deadline();
            do {
                if ($candidate->get()) {
                    $lock = $candidate;
                    break;
                }
                usleep(20_000);
            } while (hrtime(true) < $until);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            $work($lock !== null);
        } finally {
            try {
                $lock?->release();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function noteEnded(string $id): void
    {
        try {
            Cache::put(self::endedKey($id), now()->getTimestamp(), (int) config('session.lifetime') * 60 + self::LATE_SECONDS);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Seconds since $id was destroyed; PHP_INT_MAX when there is no note. */
    private function endedSince(string $id): int
    {
        try {
            $at = Cache::get(self::endedKey($id));
        } catch (Throwable $e) {
            report($e);

            return PHP_INT_MAX;
        }

        return is_int($at) ? now()->getTimestamp() - $at : PHP_INT_MAX;
    }

    /**
     * After a write: a cache based handler writes a destroyed session back into being, so one that was destroyed in
     * the meantime (possible only without the lock) is destroyed again. The note is written before the destroy, so
     * one of the two always removes the session.
     */
    private function dropIfEnded(string $id): void
    {
        if ($this->endedSince($id) === PHP_INT_MAX) {
            return;
        }
        $this->handler->destroy($id);
        $this->ended = true;
    }

    /** The id is the secret of the session: only its hash is used as a key. */
    private static function endedKey(string $id): string
    {
        return 'session.ended.'.hash('sha256', $id);
    }
}
