<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use App\Indexing\FolderIndex;
use App\Indexing\FolderIndexEntry;
use App\Indexing\InvalidIndexEntry;
use App\MediaShares\MediaShare;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * One level of a media share, page by page (task 21, Spec 16.17): reads the
 * folder index, never the file system. What an account sees is decided by
 * GrantGate::scopeVisible() in the query itself, before the count, the
 * letters and the page: a friend with one grant among 3,000 folders gets
 * total 1 and a full first page, not an empty one cut out of a page of 50.
 *
 * - Keyset paging over (parent, sort key, name): a cursor names the row a page
 *   starts after (or ends before), so a folder added or removed meanwhile does
 *   not shift the pages. Sorted by name (the sort key, no leading article), by
 *   size (largest first) or by time (newest first); ties by name.
 * - `$startsWith` jumps to the first page of a letter (`#` is everything that
 *   is not a letter): a new page loaded from the server, not a scroll in what
 *   was loaded before. `previousCursor` leads back to the rows above.
 * - A folder that lies only on the way to a grant is listed by name, with no
 *   size and no counts.
 * - One entry into the gate per call, however many things the page shows.
 */
final class LevelBrowser
{
    public const MAX_PER_PAGE = 100;

    public const SORTS = ['name', 'size', 'mtime'];

    /** The columns of each sort order: expression, direction, kind of value. */
    private const ORDER = [
        'name' => [['folder_index.sort_key collate "C"', 'asc', 'text'], ['folder_index.name collate "C"', 'asc', 'text']],
        'size' => [['folder_index.sort_size', 'desc', 'int'], ['folder_index.sort_key collate "C"', 'asc', 'text'], ['folder_index.name collate "C"', 'asc', 'text']],
        'mtime' => [['folder_index.sort_mtime', 'desc', 'time'], ['folder_index.sort_key collate "C"', 'asc', 'text'], ['folder_index.name collate "C"', 'asc', 'text']],
    ];

    public function __construct(private readonly GrantGate $gate, private readonly GrantRules $rules) {}

    /**
     * What a level is asked with, checked before anything is looked up: the path and, for the sort order, the
     * cursor. A controller asks this before it finds the share, so that bad input answers the same whether the
     * share exists, is granted or not.
     *
     * @throws InvalidCursor
     * @throws InvalidIndexEntry when $path is not a clean path
     */
    public static function assertInput(string $path, ?string $cursor, string $sort): void
    {
        FolderIndexEntry::assertCleanPath($path);
        $order = self::ORDER[$sort] ?? throw new InvalidCursor;
        if ($cursor !== null) {
            self::decode($cursor, $sort, $order);
        }
    }

    /**
     * @throws FolderNotVisible
     * @throws InvalidCursor
     * @throws InvalidIndexEntry when $path is not a clean path
     */
    public function page(
        User $user,
        MediaShare $share,
        string $path,
        ?string $cursor,
        int $perPage = 50,
        string $sort = 'name',
        ?string $filter = null,
        ?string $startsWith = null,
        bool $withRules = false,
    ): LevelPage {
        FolderIndexEntry::assertCleanPath($path);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $order = self::ORDER[$sort] ?? throw new InvalidCursor;
        $position = $cursor === null ? null : self::decode($cursor, $sort, $order);

        // The one entry into the gate of this call.
        $scoped = $this->gate->scopeVisible(FolderIndex::query(), $user, $share);
        // Wrapped, so that the columns the gate computed (visibility, sort_size, sort_mtime) can be ordered and compared by.
        $visible = FolderIndex::query()->fromSub($scoped, 'folder_index');

        // The root of a share the account sees nothing of is as closed as a folder that is not there: the
        // answer would otherwise name the share (and say it exists) to anybody with catalog.browse.
        if ($path === '' ? GrantGate::seesNothing($scoped) : (clone $visible)->where('folder_index.path', $path)->doesntExist()) {
            throw new FolderNotVisible;
        }

        $level = $visible->where('folder_index.parent_path', $path);
        $needle = $filter === null ? '' : trim($filter);
        if ($needle !== '') {
            $level->where('folder_index.name', 'ilike', '%'.addcslashes($needle, '\\%_').'%');
        }

        $total = $this->plain($level)->count();
        $letters = $this->letters($level);

        $backwards = $position !== null && $position['d'] === 'b';
        $page = clone $level;
        $this->order($page, $order, $backwards);
        if ($position !== null) {
            [$sql, $bindings] = $this->after($order, $position['k'], $backwards);
            $this->whereSql($page, $sql, $bindings);
        } elseif ($startsWith !== null && $sort === 'name' && preg_match('/^[a-z]$/', $startsWith) === 1) {
            $page->whereRaw('folder_index.sort_key collate "C" >= ?', [$startsWith]);
        }

        $rows = $page->limit($perPage)->get();
        if ($backwards) {
            $rows = $rows->reverse()->values();
        }

        // A neighbour on either side is asked for by a query of its own, so a cursor is only offered when it leads somewhere.
        $first = $rows->isEmpty() ? null : $rows->first();
        $last = $rows->isEmpty() ? null : $rows->last();
        $nextCursor = $last instanceof FolderIndex && $this->exists($level, $order, $this->values($last, $order), false)
            ? $this->encode('a', $sort, $this->values($last, $order)) : null;
        $previousCursor = $first instanceof FolderIndex && $this->exists($level, $order, $this->values($first, $order), true)
            ? $this->encode('b', $sort, $this->values($first, $order)) : null;

        return new LevelPage(
            $this->entries($share, $path, array_values($rows->all()), $withRules),
            $total,
            $nextCursor,
            $previousCursor,
            $letters,
        );
    }

    /**
     * @param  list<FolderIndex>  $rows
     * @return list<LevelEntry>
     */
    private function entries(MediaShare $share, string $path, array $rows, bool $withRules): array
    {
        $states = $withRules ? $this->rules->statesFor($share, array_map(fn (FolderIndex $row) => $row->path, $rows), $path) : [];
        $entries = [];
        foreach ($rows as $row) {
            $full = $row->getAttribute('visibility') === 'full';
            $entries[] = new LevelEntry(
                $row->name,
                $row->path,
                $full ? 'full' : 'path',
                $full ? (int) $row->size_bytes : null,
                $full ? (int) $row->entry_count : null,
                $full ? (int) $row->child_folder_count : null,
                $full ? $row->mtime : null,
                $states[$row->path] ?? null,
            );
        }

        return $entries;
    }

    /** @param  Builder<FolderIndex>  $query */
    private function plain(Builder $query): \Illuminate\Database\Query\Builder
    {
        return $query->toBase()->cloneWithout(['columns', 'orders'])->cloneWithoutBindings(['select']);
    }

    /**
     * @param  Builder<FolderIndex>  $level
     * @return list<string>
     */
    private function letters(Builder $level): array
    {
        $found = $this->plain($level)->selectRaw('distinct left(folder_index.sort_key, 1) as letter')->pluck('letter')->all();
        sort($found, SORT_STRING);

        return array_map(fn ($letter) => $letter === FolderSortKey::OTHER ? '#' : strtoupper((string) $letter), $found);
    }

    /**
     * @param  Builder<FolderIndex>  $query
     * @param  list<array{string, 'asc'|'desc', string}>  $order
     */
    private function order(Builder $query, array $order, bool $backwards): void
    {
        foreach ($order as [$expression, $direction]) {
            $this->orderSql($query, $expression.' '.($backwards ? ($direction === 'asc' ? 'desc' : 'asc') : $direction));
        }
    }

    /**
     * The condition "after this row" in the sort order, or "before" when $backwards.
     *
     * @param  list<array{string, 'asc'|'desc', string}>  $order
     * @param  list<int|string>  $values
     * @return array{string, list<int|string>}
     */
    private function after(array $order, array $values, bool $backwards): array
    {
        $alternatives = [];
        $bindings = [];
        foreach ($order as $i => [$expression, $direction, $kind]) {
            $parts = [];
            for ($j = 0; $j < $i; $j++) {
                $parts[] = $order[$j][0].' = '.$this->param($order[$j][2]);
                $bindings[] = $values[$j];
            }
            $forward = $direction === 'asc';
            $parts[] = $expression.' '.($forward !== $backwards ? '>' : '<').' '.$this->param($kind);
            $bindings[] = $values[$i];
            $alternatives[] = '('.implode(' and ', $parts).')';
        }

        return ['('.implode(' or ', $alternatives).')', $bindings];
    }

    /**
     * @param  Builder<FolderIndex>  $level
     * @param  list<array{string, 'asc'|'desc', string}>  $order
     * @param  list<int|string>  $values
     */
    private function exists(Builder $level, array $order, array $values, bool $before): bool
    {
        [$sql, $bindings] = $this->after($order, $values, $before);
        $query = clone $level;
        $this->whereSql($query, $sql, $bindings);

        return $query->exists();
    }

    /**
     * @param  Builder<FolderIndex>  $query
     * @param  list<int|string>  $bindings
     */
    private function whereSql(Builder $query, string $sql, array $bindings): void
    {
        // @phpstan-ignore argument.type (the SQL is made of the constant ORDER table of this class and placeholders, never of input)
        $query->whereRaw($sql, $bindings);
    }

    /** @param  Builder<FolderIndex>  $query */
    private function orderSql(Builder $query, string $sql): void
    {
        // @phpstan-ignore argument.type (the SQL is made of the constant ORDER table of this class, never of input)
        $query->orderByRaw($sql);
    }

    private function param(string $kind): string
    {
        return match ($kind) {
            'int' => '?::bigint',
            'time' => '?::timestamptz',
            default => '?::text',
        };
    }

    /**
     * @param  list<array{string, 'asc'|'desc', string}>  $order
     * @return list<int|string>
     */
    private function values(FolderIndex $row, array $order): array
    {
        $values = [];
        foreach ($order as [$expression, , $kind]) {
            $values[] = match (true) {
                str_contains($expression, 'sort_size') => (int) $row->getAttribute('sort_size'),
                str_contains($expression, 'sort_mtime') => Carbon::parse((string) $row->getAttribute('sort_mtime'))->format('Y-m-d H:i:sP'),
                str_contains($expression, 'sort_key') => $row->sort_key,
                default => $row->name,
            };
        }

        return $values;
    }

    /** @param  list<int|string>  $values */
    private function encode(string $direction, string $sort, array $values): string
    {
        return rtrim(strtr(base64_encode(json_encode(['d' => $direction, 's' => $sort, 'k' => $values], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * @param  list<array{string, 'asc'|'desc', string}>  $order
     * @return array{d: 'a'|'b', k: list<int|string>}
     *
     * @throws InvalidCursor
     */
    private static function decode(string $cursor, string $sort, array $order): array
    {
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);
        if (! is_array($data) || ($data['s'] ?? null) !== $sort || ! in_array($data['d'] ?? null, ['a', 'b'], true) || ! is_array($data['k'] ?? null) || count($data['k']) !== count($order)) {
            throw new InvalidCursor;
        }

        $values = [];
        foreach (array_values($data['k']) as $i => $value) {
            $kind = $order[$i][2];
            $valid = match ($kind) {
                'int' => is_int($value) && $value >= 0,
                'time' => is_string($value) && self::isTime($value),
                // PostgreSQL holds no NUL byte: a value with one is no value of this cursor.
                default => is_string($value) && strlen($value) <= 4096 && ! str_contains($value, "\0"),
            };
            if (! $valid) {
                throw new InvalidCursor;
            }
            $values[] = $value;
        }

        return ['d' => $data['d'], 'k' => $values];
    }

    /**
     * A time as this class writes them: one that exists, in a year from 1 (PostgreSQL has no year 0), with an
     * offset of at most 15:59 (beyond that PostgreSQL refuses it).
     */
    private static function isTime(string $value): bool
    {
        if (preg_match('/^(?!0000)\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}[+-](0\d|1[0-5]):[0-5]\d\z/', $value) !== 1) {
            return false;
        }
        $time = DateTimeImmutable::createFromFormat('Y-m-d H:i:sP', $value);

        // A day or an hour that does not exist rolls over into another one: the text then differs.
        return $time !== false && $time->format('Y-m-d H:i:sP') === $value;
    }
}
