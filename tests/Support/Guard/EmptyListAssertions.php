<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Guard;

/**
 * Finds `assertJson` calls that carry an empty list as an expected value.
 *
 * `assertJson(['kinds' => []])` checks that the expected structure is a subset of the response
 * (array_replace_recursive), and an empty array is a subset of every array. The assertion stays green
 * when the guard it is meant to prove is removed.
 *
 * Not reported on purpose: `assertJsonFragment` (it looks for the text `"kinds":[]` in the response,
 * which an empty list does not match by accident), `assertJsonPath`/`assertExactJson` (exact), and an
 * `assertJson` whose first argument is a closure (`where('kinds', [])` compares exactly).
 *
 * What this cannot do: it reads tokens, so it only sees a literal `[]` or `array()` written inside
 * the call. An expected value passed in through a variable, a dataset, a helper or `collect()->all()`
 * is invisible to it, and so is a custom helper that wraps `assertJson`. It scans the files it is
 * given; the test calls it for `tests/` and `packages/*\/tests/`. No behaviour test can find this
 * class of mistake: the assertion passes either way. That is why a token scan is the best available
 * check.
 */
final class EmptyListAssertions
{
    /** Methods whose array argument is compared as a subset of the response (PHP method names ignore case). */
    private const SUBSET_METHODS = ['assertjson'];

    /**
     * @return list<string> one `file:line` entry per offending call
     */
    public static function scan(string $source, string $file): array
    {
        $tokens = token_get_all($source);
        $found = [];

        foreach ($tokens as $i => $token) {
            if (! is_array($token) || $token[0] !== T_STRING || ! in_array(strtolower($token[1]), self::SUBSET_METHODS, true)) {
                continue;
            }
            $open = self::next($tokens, $i);
            if ($open === null || $tokens[$open] !== '(') {
                continue;
            }
            $first = self::next($tokens, $open);
            if ($first !== null && is_array($tokens[$first]) && in_array($tokens[$first][0], [T_FN, T_FUNCTION, T_STATIC], true)) {
                // A closure builds its expectation with where()/whereContains() calls, which compare exactly.
                continue;
            }
            $line = self::emptyListLine($tokens, $open);
            if ($line !== null) {
                $found[] = $file.':'.$line;
            }
        }

        return $found;
    }

    /**
     * @param  list<array{int, string, int}|string>  $tokens
     */
    private static function emptyListLine(array $tokens, int $open): ?int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $open; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === '(') {
                $depth++;
            } elseif ($token === ')') {
                $depth--;
                if ($depth === 0) {
                    return null;
                }
            } elseif ($token === '[') {
                $next = self::next($tokens, $i);
                if ($next !== null && $tokens[$next] === ']' && ! self::isIndexAccess($tokens, $i)) {
                    return self::lineAt($tokens, $i);
                }
            } elseif (is_array($token) && $token[0] === T_ARRAY) {
                $paren = self::next($tokens, $i);
                $close = $paren === null ? null : self::next($tokens, $paren);
                if ($paren !== null && $close !== null && $tokens[$paren] === '(' && $tokens[$close] === ')') {
                    return $token[2];
                }
            }
        }

        return null;
    }

    /**
     * `$rows[]` appends; it is not an empty array literal.
     *
     * @param  list<array{int, string, int}|string>  $tokens
     */
    private static function isIndexAccess(array $tokens, int $bracket): bool
    {
        for ($i = $bracket - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return is_array($token) ? in_array($token[0], [T_VARIABLE, T_STRING], true) : in_array($token, [']', ')'], true);
        }

        return false;
    }

    /**
     * @param  list<array{int, string, int}|string>  $tokens
     */
    private static function next(array $tokens, int $from): ?int
    {
        $count = count($tokens);
        for ($i = $from + 1; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }

    /**
     * @param  list<array{int, string, int}|string>  $tokens
     */
    private static function lineAt(array $tokens, int $index): int
    {
        for ($i = $index; $i >= 0; $i--) {
            if (is_array($tokens[$i])) {
                return $tokens[$i][2] + substr_count(implode('', array_map(fn ($t) => is_array($t) ? $t[1] : $t, array_slice($tokens, $i, $index - $i))), "\n");
            }
        }

        return 1;
    }
}
