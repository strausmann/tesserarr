<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Session;

use BackedEnum;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;
use UnitEnum;

use function Illuminate\Support\enum_value;

/**
 * A session store that does not write its whole copy back at the end of a request (ADR-0043):
 *
 * - save() reads the stored session again and merges what this request changed into it (SessionMerge). A request
 *   that changed nothing writes the stored data back as it is, for the lifetime.
 * - A session that ended while the request ran (signed out, invalidated, new id, deleted) is not written again, and
 *   StartSession then sends no cookie for it (hasEnded()). A new session, which was never stored, is told apart by
 *   what was read at the start.
 * - A change of the id deletes the old row and takes along only what that delete itself returned.
 *
 * Sessions are rows of the sessions table (RequiredSession), written only while the row still carries what was read
 * (DatabaseSessionHandler) and read again otherwise: no lock, and nothing is overwritten or brought back. Their data
 * is JSON (`session.serialization`, config/session.php): the merge never unserializes stored data.
 */
trait MergesOnSave
{
    /** How long, and at least how often, a write over a row that keeps changing is tried. */
    private const WRITE_SECONDS = 1;

    private const WRITE_ATTEMPTS = 3;

    /** Flashed key to the stamp of the flash that set it. */
    private const STAMPS = '_flash.stamp';

    /** How long the id of a destroyed session counts as just ended. */
    private const LATE_SECONDS = 60;

    /** @var array<array-key, mixed> what was stored when this request last read or wrote it */
    private array $base = [];

    /** The id whose stored data this request carries; null for a session that was never read from storage. */
    private ?string $origin = null;

    /** The request arrived with an id that was destroyed just before. */
    private bool $late = false;

    /** The request carries data of a session somebody else ended. */
    private bool $orphaned = false;

    private bool $ended = false;

    /** The stored CSRF token is another one than this request worked with. */
    private bool $tokenReplaced = false;

    /**
     * Every flash gets a stamp of its own. A message set again with the same text would otherwise leave the stored
     * data as it was, and a request that ages the old one would take it along (SessionMerge).
     */
    public function flash(BackedEnum|UnitEnum|string $key, $value = true)
    {
        parent::flash($key, $value);

        $stamps = (array) $this->get(self::STAMPS, []);
        $stamps[enum_value($key)] = Str::random(8);
        $this->put(self::STAMPS, $stamps);
    }

    public function save()
    {
        $this->ageFlashData();
        $this->pruneStamps();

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

    /** True after start() when the request came with the id of a session that just ended; it read nothing. */
    public function startedEnded(): bool
    {
        return $this->late;
    }

    /**
     * True after start() when nothing stored was read: no cookie, a session that just ended, or one whose row is
     * gone. Saving such a session writes a row.
     */
    public function startedEmpty(): bool
    {
        return $this->origin === null;
    }

    /** The empty session of such a request goes on under a new id: the old one is not written again. */
    public function startAfresh(): void
    {
        $this->setId(null);
        $this->late = false;
    }

    public function flush()
    {
        parent::flush();

        // Nothing is carried over: what comes now is written as it is.
        $this->origin = null;
        $this->orphaned = false;
    }

    /**
     * A stored session that gets a new id leaves no row behind, whether or not the caller asked to destroy it: the
     * old id must not go on working, and only the request that deleted the row may carry its data on.
     */
    public function migrate($destroy = false)
    {
        $old = (string) $this->getId();
        $carries = $this->origin === $old;
        if ($carries) {
            $taken = $this->table()->take($old);
            if ($taken === '') {
                $this->orphaned = true;
            } else {
                $this->takeOver($this->decode($taken));
            }
        }
        if ($carries || $destroy) {
            $this->noteEnded($old);
        }
        $migrated = parent::migrate($destroy);
        $this->origin = null;

        return $migrated;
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
        $this->late = $data === [] && $this->endedSince($id) <= self::LATE_SECONDS;

        return $data;
    }

    private function persist(): void
    {
        $id = (string) $this->getId();
        $mine = $this->normalised($this->attributes);
        $this->tokenReplaced = false;
        $this->ended = $this->orphaned;
        if ($this->ended) {
            return;
        }

        if ($this->origin !== $id) {
            // Nothing was read under this id: whatever the handler remembers from an earlier one does not count.
            $this->table()->setExists(false);
            $this->handler->write($id, $this->encode($mine));
            $this->origin = $id;
        } else {
            $this->writeOver($id, $mine);
        }
        // This request's view, not the merged one: a later save() must not undo what others stored.
        $this->base = $mine;
    }

    /** @param  array<array-key, mixed>  $mine */
    private function writeOver(string $id, array $mine): void
    {
        $until = hrtime(true) + self::WRITE_SECONDS * 1_000_000_000;
        $attempt = 0;
        do {
            $stored = $this->stored($id);
            if ($stored === '') {
                $this->ended = true;

                return;
            }
            // A failed write may mean the row is gone, so it is read again also for a request that changed nothing.
            if ($this->table()->replace($id, $stored, $this->merged($stored, $mine))) {
                return;
            }
        } while (++$attempt < self::WRITE_ATTEMPTS || hrtime(true) < $until);

        $this->ended = $this->stored($id) === '';
        if (! $this->ended && ! SessionMerge::same($this->base, $mine)) {
            report(new RuntimeException('A session kept changing while it was saved; this request\'s changes are not stored.'));
        }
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
        // The error bag is an object in a running request: compared and merged in its stored form, as one value.
        $this->prepareErrorBagForSerialization();
        $merged = SessionMerge::merge($this->base, $this->normalised($this->attributes), $theirs);
        // Flashed by another request since this one read: a new key, or one set anew.
        $seen = (array) Arr::get($this->base, '_flash.old', []);
        $inherited = array_values(array_filter(
            (array) Arr::get($theirs, '_flash.old', []),
            fn (mixed $key): bool => ! in_array($key, $seen, true) || SessionMerge::setAnew($this->base, $theirs, (string) $key),
        ));
        if ($inherited !== []) {
            Arr::set($merged, '_flash.old', array_values(array_diff((array) Arr::get($merged, '_flash.old', []), $inherited)));
            Arr::set($merged, '_flash.new', array_values(array_unique([...(array) Arr::get($merged, '_flash.new', []), ...$inherited])));
        }
        $this->attributes = $merged;
        $this->base = $theirs;
        $this->marshalErrorBag();
    }

    /** A stamp goes with its message. */
    private function pruneStamps(): void
    {
        if (! $this->has(self::STAMPS)) {
            return;
        }
        $flashed = array_map('strval', [...(array) $this->get('_flash.old', []), ...(array) $this->get('_flash.new', [])]);
        $stamps = array_intersect_key((array) $this->get(self::STAMPS), array_flip($flashed));
        if ($stamps === []) {
            $this->forget(self::STAMPS);
        } else {
            $this->put(self::STAMPS, $stamps);
        }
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

    private function table(): DatabaseSessionHandler
    {
        return $this->handler instanceof DatabaseSessionHandler
            ? $this->handler
            : throw new LogicException('A merging session store needs the sessions table.');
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

    /** The id is the secret of the session: only its hash is used as a key. */
    private static function endedKey(string $id): string
    {
        return 'session.ended.'.hash('sha256', $id);
    }
}
