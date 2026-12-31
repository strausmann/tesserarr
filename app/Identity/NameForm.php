<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use Normalizer;
use Spoofchecker;

/**
 * What a name of this instance (username, display name, role) may carry and
 * when one can be taken for another. The one place for both.
 */
final class NameForm
{
    /**
     * Characters nobody sees: control and format characters, line and paragraph separators, and every
     * default-ignorable code point (zero-width characters, variation selectors, the Hangul fillers U+115F,
     * U+1160, U+3164 and U+FFA0, which count as letters).
     */
    private const INVISIBLE = '/[\p{C}\p{Zl}\p{Zp}\p{Default_Ignorable_Code_Point}]+/u';

    /** Also true for text that is no UTF-8. */
    public static function hasInvisible(string $name): bool
    {
        return preg_match(self::INVISIBLE, $name) !== 0;
    }

    public static function withoutInvisible(string $name): string
    {
        return (string) preg_replace(self::INVISIBLE, '', $name);
    }

    /**
     * The first of $taken that a person can take for $name, or null: the same without case, or one of ICU's
     * confusables (a Cyrillic letter for a Latin one, a digit for a letter). The check of ICU knows no case
     * folding and ext-intl offers no skeleton to fold, so both names are compared in every usual writing: as
     * given, lower, upper, a capital first letter and capitals on every word.
     *
     * @param  iterable<string>  $taken
     */
    public static function lookAlikeOf(string $name, iterable $taken): ?string
    {
        $checker = new Spoofchecker;
        $writings = self::writingsOf($name);
        foreach ($taken as $other) {
            foreach (self::writingsOf($other) as $theirs) {
                foreach ($writings as $mine) {
                    if ($mine === $theirs || $checker->areConfusable($mine, $theirs)) {
                        return $other;
                    }
                }
            }
        }

        return null;
    }

    /** NFKC, every run of white space one space, none at the ends. Invisible characters stay, for a rule to refuse. */
    public static function normalised(string $name): string
    {
        $form = Normalizer::normalize($name, Normalizer::FORM_KC);
        $name = $form === false ? $name : $form;

        return trim(preg_replace('/[\s\p{Z}]+/u', ' ', $name) ?? $name);
    }

    /** @return list<string> */
    private static function writingsOf(string $name): array
    {
        $name = self::withoutInvisible(self::normalised($name));
        $lower = mb_strtolower($name);

        return array_values(array_unique([
            $name,
            $lower,
            mb_strtoupper($name),
            mb_strtoupper(mb_substr($lower, 0, 1)).mb_substr($lower, 1),
            mb_convert_case($name, MB_CASE_TITLE),
        ]));
    }
}
