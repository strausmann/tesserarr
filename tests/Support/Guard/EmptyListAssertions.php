<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Guard;

/**
 * Finds subset assertions that carry an empty list as an expected value.
 *
 * `assertJson(['kinds' => []])` checks that the expected structure is a subset of the response, and
 * an empty array is a subset of every array. The assertion stays green when the guard it is meant to
 * prove is removed.
 *
 * What this cannot do: it reads tokens, so it only sees a literal `[]` or `array()` written inside
 * the call. An expected value passed in through a variable, a dataset or a helper is invisible to it.
 * Comments and strings are not code to it, but a custom helper that wraps `assertJson` is not
 * recognised either. No behaviour test can find this class of mistake: the assertion passes either
 * way. That is why a token scan is the best available check.
 */
final class EmptyListAssertions
{
    /** Methods whose array argument is compared as a subset of the response. */
    private const SUBSET_METHODS = ['assertJson', 'assertJsonFragment'];

    /**
     * @return list<string> one `file:line` entry per offending call
     */
    public static function scan(string $source, string $file): array
    {
        $tokens = token_get_all($source);
        $found = [];

        foreach ($tokens as $i => $token) {
            if (! is_array($token) || $token[0] !== T_STRING || ! in_array($token[1], self::SUBSET_METHODS, true)) {
                continue;
            }
            $open = self::next($tokens, $i);
            if ($open === null || $tokens[$open] !== '(') {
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
