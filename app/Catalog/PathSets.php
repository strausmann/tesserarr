<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

/**
 * The SQL for comparing paths with a whole set of paths at once: a query takes the set as one PostgreSQL array, so
 * its parameters and its work do not grow with folders times paths. Segments are counted as in
 * FolderIndexEntry::depthOf(). It decides nothing about what anybody sees.
 */
final class PathSets
{
    /**
     * The first segments of the path in $column, as many as the next binding says. A path with fewer segments is
     * itself, so it never equals a path of that depth.
     *
     * @param  literal-string  $column
     * @return literal-string
     */
    public static function prefix(string $column): string
    {
        return "array_to_string((string_to_array({$column}, '/'))[1:?::int], '/')";
    }

    /**
     * A PostgreSQL array literal of $values, each quoted: one bound parameter for any number of them.
     *
     * @param  list<string>  $values
     */
    public static function textArray(array $values): string
    {
        return '{'.implode(',', array_map(fn (string $value) => '"'.addcslashes($value, '\\"').'"', $values)).'}';
    }
}
