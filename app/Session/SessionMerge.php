<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Session;

use Illuminate\Support\Arr;

/**
 * Three-way merge of session data when a request saves (ADR-0043): $base is what the request loaded, $mine what it
 * holds now, $theirs what is stored now. What the request did not change stays as stored.
 *
 * What belongs together and how deep it is merged is listed here and nowhere else:
 *
 * - The sign-in state (GROUP, and GROUP_PATHS) is one unit. A request that changed any part of it writes all of it,
 *   one that changed none writes none of it, so the account, its epoch and what its second factor proved are never
 *   put together from two requests.
 * - MAPS are the top-level keys that hold independent entries under one name, with the number of levels that are
 *   entries: `confirmation.proofs.<action>` is two. An entry itself is never merged: a proof, a flow or a
 *   reservation is one value with fields that only fit each other.
 * - The two lists of flashed keys are merged as sets, so a flash set by one request is not forgotten by another that
 *   aged its own.
 * - Every other top-level key is one value.
 *
 * Where both changed the same value the later save wins. A removal wins over a value the other request left alone,
 * never over one the other request set anew.
 */
final class SessionMerge
{
    /** Top-level keys of the sign-in state: the guard's id and password hash, the epoch, Fortify's pending sign-in. */
    private const GROUP = '/\A(login|auth|login_.+|password_hash_.+)\z/';

    /** Parts of the sign-in state below a top-level key: what this sign-in was and what its second factor proved. */
    private const GROUP_PATHS = [['mfa', 'context']];

    private const MAPS = [
        'confirmation' => 2,
        'connections' => 1,
        'header' => 1,
        'invitation' => 2,
        'mfa' => 1,
        'oidc' => 2,
        'plex' => 1,
    ];

    /**
     * @param  array<array-key, mixed>  $base
     * @param  array<array-key, mixed>  $mine
     * @param  array<array-key, mixed>  $theirs
     * @return array<array-key, mixed>
     */
    public static function merge(array $base, array $mine, array $theirs): array
    {
        $group = [self::group($base), self::group($mine), self::group($theirs)];
        $signIn = self::same($group[0], $group[1]) ? $group[2] : $group[1];
        $base = self::withoutGroup($base);
        $mine = self::withoutGroup($mine);
        $theirs = self::withoutGroup($theirs);

        $merged = [];
        foreach (array_keys($base + $mine + $theirs) as $key) {
            if ($key === '_flash') {
                $merged[$key] = self::flash($base, $mine, $theirs);

                continue;
            }
            $merged = self::pick($merged, $key, $base, $mine, $theirs, self::MAPS[$key] ?? 0);
        }
        $merged = self::restoreFlashed($merged, $base, $mine, $theirs);

        foreach ($signIn as $path => $value) {
            [$top, $below] = explode("\0", $path."\0");
            if ($below === '') {
                $merged[$top] = $value;
            } else {
                $entries = is_array($merged[$top] ?? null) ? $merged[$top] : [];
                $entries[$below] = $value;
                $merged[$top] = $entries;
            }
        }

        return $merged;
    }

    /** Equal in content; the order of the keys does not count. */
    public static function same(mixed $a, mixed $b): bool
    {
        if (! is_array($a) || ! is_array($b)) {
            return $a === $b;
        }
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $key => $value) {
            if (! array_key_exists($key, $b) || ! self::same($value, $b[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Puts the value of $key into $merged, or leaves it out when the winner removed it.
     *
     * @param  array<array-key, mixed>  $merged
     * @param  array<array-key, mixed>  $base
     * @param  array<array-key, mixed>  $mine
     * @param  array<array-key, mixed>  $theirs
     * @return array<array-key, mixed>
     */
    private static function pick(array $merged, int|string $key, array $base, array $mine, array $theirs, int $depth): array
    {
        $values = [$base[$key] ?? [], $mine[$key] ?? [], $theirs[$key] ?? []];
        if ($depth > 0 && is_array($values[0]) && is_array($values[1]) && is_array($values[2])) {
            $entries = [];
            foreach (array_keys($values[0] + $values[1] + $values[2]) as $entry) {
                $entries = self::pick($entries, $entry, $values[0], $values[1], $values[2], $depth - 1);
            }
            if ($entries !== []) {
                $merged[$key] = $entries;
            }

            return $merged;
        }

        $slot = static fn (array $side): array => array_key_exists($key, $side) ? [$side[$key]] : [];
        [$was, $is, $stored] = [$slot($base), $slot($mine), $slot($theirs)];
        $winner = $is;
        if (self::same($was, $is) || ($is === [] && $stored !== [] && ! self::same($was, $stored))) {
            $winner = $stored;
        }
        if ($winner !== []) {
            $merged[$key] = $winner[0];
        }

        return $merged;
    }

    /**
     * Whether $side set the flashed $key again since $base: another value, or a new stamp where the value is the
     * same as before (MergesOnSave::flash). A message that was removed, as by ageing, was not set.
     *
     * @param  array<array-key, mixed>  $base
     * @param  array<array-key, mixed>  $side
     */
    public static function setAnew(array $base, array $side, string $key): bool
    {
        $stamp = $side['_flash']['stamp'][$key] ?? null;

        return Arr::has($side, $key)
            && (($stamp !== null && $stamp !== ($base['_flash']['stamp'][$key] ?? null))
                || ! self::same(Arr::get($base, $key), Arr::get($side, $key)));
    }

    /**
     * The two lists of flashed keys as sets. A key leaves a list when this request took it off and the other one did
     * not set it anew, and it is on the list when this request set it anew: a value that survives the merge keeps
     * the mark that lets it expire. The stamps are merged entry by entry and kept for the listed keys.
     *
     * @param  array<array-key, mixed>  $base
     * @param  array<array-key, mixed>  $mine
     * @param  array<array-key, mixed>  $theirs
     * @return array<array-key, mixed>
     */
    private static function flash(array $base, array $mine, array $theirs): array
    {
        $lists = [(array) ($base['_flash'] ?? []), (array) ($mine['_flash'] ?? []), (array) ($theirs['_flash'] ?? [])];

        $merged = [];
        foreach (array_keys($lists[0] + $lists[1] + $lists[2]) as $list) {
            if ($list === 'stamp') {
                continue;
            }
            [$was, $is, $stored] = [(array) ($lists[0][$list] ?? []), (array) ($lists[1][$list] ?? []), (array) ($lists[2][$list] ?? [])];
            $removed = array_filter(array_diff($was, $is), static fn (mixed $key): bool => ! self::setAnew($base, $theirs, (string) $key));
            $added = array_filter($is, static fn (mixed $key): bool => ! in_array($key, $was, true) || self::setAnew($base, $mine, (string) $key));
            $merged[$list] = array_values(array_unique([...array_diff($stored, $removed), ...$added]));
        }

        $stamps = [];
        $sides = [(array) ($lists[0]['stamp'] ?? []), (array) ($lists[1]['stamp'] ?? []), (array) ($lists[2]['stamp'] ?? [])];
        $listed = array_map('strval', array_merge([], ...array_values($merged)));
        foreach ($listed as $key) {
            $stamps = self::pick($stamps, $key, $sides[0], $sides[1], $sides[2], 0);
        }
        if ($stamps !== []) {
            $merged['stamp'] = $stamps;
        }

        return $merged;
    }

    /**
     * A message set anew wins over a request that only aged it away, also where its text is the one from before and
     * the three-way merge of the value alone would take the removal.
     *
     * @param  array<array-key, mixed>  $merged
     * @param  array<array-key, mixed>  $base
     * @param  array<array-key, mixed>  $mine
     * @param  array<array-key, mixed>  $theirs
     * @return array<array-key, mixed>
     */
    private static function restoreFlashed(array $merged, array $base, array $mine, array $theirs): array
    {
        foreach ((array) ($merged['_flash']['stamp'] ?? []) as $key => $stamp) {
            $key = (string) $key;
            $side = match (true) {
                self::setAnew($base, $mine, $key) => $mine,
                self::setAnew($base, $theirs, $key) => $theirs,
                default => null,
            };
            if ($side !== null) {
                Arr::set($merged, $key, Arr::get($side, $key));
            }
        }

        return $merged;
    }

    /**
     * The sign-in state of $data, by path; the two parts of a path are separated by a NUL byte.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private static function group(array $data): array
    {
        $group = [];
        foreach ($data as $key => $value) {
            if (preg_match(self::GROUP, (string) $key) === 1) {
                $group[(string) $key] = $value;
            }
        }
        foreach (self::GROUP_PATHS as [$top, $below]) {
            if (is_array($data[$top] ?? null) && array_key_exists($below, $data[$top])) {
                $group[$top."\0".$below] = $data[$top][$below];
            }
        }

        return $group;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function withoutGroup(array $data): array
    {
        foreach (array_keys($data) as $key) {
            if (preg_match(self::GROUP, (string) $key) === 1) {
                unset($data[$key]);
            }
        }
        foreach (self::GROUP_PATHS as [$top, $below]) {
            if (is_array($data[$top] ?? null)) {
                unset($data[$top][$below]);
                if ($data[$top] === []) {
                    unset($data[$top]);
                }
            }
        }

        return $data;
    }
}
