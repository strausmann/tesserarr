<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support;

/**
 * What a list does with the page number or the cursor it is given in the address. The address is typed by hand, kept
 * in a bookmark and edited by anyone, so no value of it is an error: a number that makes no sense is the first page, a
 * page behind the end is the last one that exists, and a cursor nobody can have is none. Never a 500 (a value beyond the
 * range of the database column), never an empty page that says "nothing here" about a list that is not empty.
 *
 * One place for every list that is read in pages (the accounts: page numbers; the audit log: cursors).
 */
final class PageParameter
{
    /**
     * The page to show: a whole number from 1 to the last page of `$total` rows; the first page for anything else.
     */
    public static function page(mixed $raw, int $total, int $perPage): int
    {
        $last = max(1, (int) ceil($total / max(1, $perPage)));
        // Digits beyond what an integer holds are still "far behind the end": the last page, not the first.
        $page = self::positiveInt($raw) ?? (is_string($raw) && preg_match('/\A[1-9][0-9]*\z/', $raw) === 1 ? PHP_INT_MAX : 1);

        return min($page, $last);
    }

    /**
     * A cursor (the id of a row): a whole number from 1 up to what a database column holds; null for anything else.
     */
    public static function cursor(mixed $raw): ?int
    {
        return self::positiveInt($raw);
    }

    private static function positiveInt(mixed $raw): ?int
    {
        if (! is_string($raw) && ! is_int($raw)) {
            return null;
        }
        // Digits only: no sign, no decimal point, no exponent, no spaces. A number beyond PHP_INT_MAX stays a string
        // of digits and is refused by the range check below, the same as a number beyond a bigint column.
        $text = (string) $raw;
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $text) !== 1) {
            return null;
        }
        $value = filter_var($text, FILTER_VALIDATE_INT);

        return $value === false ? null : $value;
    }
}
