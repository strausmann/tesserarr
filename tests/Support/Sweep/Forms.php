<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Sweep;

/**
 * The shapes in which a text can sit inside stored data without being readable
 * as itself: URL-encoded (a query string, a log line) and Base64 (the
 * `sessions` table keeps its payload as Base64, DatabaseSessionHandler).
 *
 * Base64 turns three bytes into four characters, so the same text looks
 * different depending on where it starts inside a group of three. Only the
 * characters that depend on nothing but the text are searched: for the three
 * alignments (the text starts at byte 0, 1 or 2 of a group), the characters
 * that mix in the neighbouring bytes are dropped on both sides.
 */
final class Forms
{
    /**
     * Every form of $text that a search looks for, keyed by its name. The
     * plain form is first; a form that equals the plain one is left out.
     *
     * @return array<string, string>
     */
    public static function of(string $text): array
    {
        $forms = ['plain' => $text];

        $encoded = rawurlencode($text);
        if ($encoded !== $text) {
            $forms['url-encoded'] = $encoded;
        }

        foreach (self::base64($text) as $offset => $form) {
            $forms["base64+{$offset}"] = $form;
        }

        return $forms;
    }

    /**
     * The characters of the Base64 text of $text that no neighbour changes,
     * for each of the three alignments.
     *
     * @return array<int, string>
     */
    public static function base64(string $text): array
    {
        $forms = [];
        $length = strlen($text);

        foreach ([0, 1, 2] as $offset) {
            $encoded = base64_encode(str_repeat("\0", $offset).$text);
            // Characters that still hold bits of the prefix: none, two or three.
            $skip = [0, 2, 3][$offset];
            $total = $offset + $length;
            // Full groups are exact; a last partial group is exact for one
            // (one byte left) or two (two bytes left) characters.
            $end = intdiv($total, 3) * 4 + [0, 1, 2][$total % 3];
            $form = substr($encoded, $skip, $end - $skip);

            if (strlen($form) >= 8) {
                $forms[$offset] = $form;
            }
        }

        return $forms;
    }

    /**
     * The names of the forms of $text that $haystack holds. The plain and the
     * URL-encoded form ignore case (an address is stored in any case), the
     * Base64 forms do not (the case of a Base64 character is part of it).
     *
     * @return list<string>
     */
    public static function foundIn(string $haystack, string $text): array
    {
        $found = [];
        foreach (self::of($text) as $name => $form) {
            $caseBlind = $name === 'plain' || $name === 'url-encoded';
            if ($caseBlind ? stripos($haystack, $form) !== false : str_contains($haystack, $form)) {
                $found[] = $name;
            }
        }

        return $found;
    }
}
