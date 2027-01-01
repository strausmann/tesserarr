<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use IntlChar;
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
     * U+1160, U+3164 and U+FFA0, which count as letters), and the characters that are drawn blank without being
     * either: the empty Braille pattern U+2800, the Egyptian blanks U+13441 and U+13442, the Khitan filler
     * U+16FE4 and the null notehead U+1D159. White space is not among them: normalised() makes one space of it.
     */
    private const INVISIBLE = '/[\p{C}\p{Zl}\p{Zp}\p{Default_Ignorable_Code_Point}\x{2800}\x{13441}\x{13442}\x{16FE4}\x{1D159}]+/u';

    /** The marks of no writing of their own: the combining diacritics and the Japanese voicing marks. */
    private const SHARED_MARKS = '/\A[\x{0300}-\x{036F}\x{1AB0}-\x{1AFF}\x{1DC0}-\x{1DFF}\x{20D0}-\x{20FF}\x{FE20}-\x{FE2F}\x{3099}\x{309A}]\z/u';

    /**
     * The ASCII characters of an ordinary name. Between two such names ICU's confusables are exactly: 0 and O,
     * 1, I and l, m and rn (NameFormTest compares this with ICU).
     */
    private const PLAIN = '/\A[A-Za-z0-9._ -]*\z/';

    private const PLAIN_SKELETON = ['0' => 'O', '1' => 'l', 'I' => 'l', 'm' => 'rn'];

    private const ZWNJ = "\u{200C}";

    private const ZWJ = "\u{200D}";

    private const EMOJI_SELECTOR = "\u{FE0F}";

    private const KEYCAP = "\u{20E3}";

    private const PICTOGRAPH = '/\A\p{Extended_Pictographic}\z/u';

    private const SKIN_TONE = '/\A[\x{1F3FB}-\x{1F3FF}]\z/u';

    private const BLACK_FLAG = "\u{1F3F4}";

    /**
     * The flags of subdivisions that are drawn as such (RGI), England, Scotland and Wales: the six tag characters
     * after a black flag, the closing U+E007F among them.
     */
    private const FLAGS = [
        "\u{E0067}\u{E0062}\u{E0065}\u{E006E}\u{E0067}\u{E007F}",
        "\u{E0067}\u{E0062}\u{E0073}\u{E0063}\u{E0074}\u{E007F}",
        "\u{E0067}\u{E0062}\u{E0077}\u{E006C}\u{E0073}\u{E007F}",
    ];

    private const FLAG_LENGTH = 6;

    /**
     * Bytes up to which a text is normalised. ICU orders a long run of combining marks in quadratic time, and every
     * name and address this instance stores is far shorter: a longer text is left as it is, for a rule to refuse.
     */
    public const LONGEST_NORMALISED = 4096;

    /** Canonical_Combining_Class of a virama (RFC 5892, appendix A). */
    private const VIRAMA = 9;

    /**
     * Does a display name carry a character nobody sees that its writing does not need? Emoji sequences
     * (U+FE0F, the zero-width joiner inside them, keycaps, the tags of the three subdivision flags) and the
     * joiners where RFC 5892 allows them are needed; anything alone or piled up is not. Usernames stay strict: hasInvisible(). Also true for text
     * that is no UTF-8.
     */
    public static function hasHidden(string $name): bool
    {
        if (! mb_check_encoding($name, 'UTF-8')) {
            return true;
        }

        return self::hidden(mb_str_split($name)) !== [];
    }

    /** $name without what hasHidden() refuses, in NFC again. */
    public static function withoutHidden(string $name): string
    {
        $chars = mb_str_split($name);
        $left = implode('', array_diff_key($chars, self::hidden($chars)));
        $composed = Normalizer::normalize($left, Normalizer::FORM_C);

        return $composed === false ? $left : $composed;
    }

    /**
     * The indexes of the invisible characters the writing does not need.
     *
     * @param  list<string>  $chars
     * @return array<int, true>
     */
    private static function hidden(array $chars): array
    {
        $hidden = [];
        $flags = self::flagTags($chars);
        foreach ($chars as $i => $char) {
            if (preg_match(self::INVISIBLE, $char) === 0) {
                continue;
            }
            $needed = match ($char) {
                self::EMOJI_SELECTOR => self::selects($chars, $i),
                self::ZWJ => self::afterVirama($chars, $i) || self::joinsEmoji($chars, $i),
                self::ZWNJ => self::afterVirama($chars, $i) || self::breaksCursive($chars, $i),
                default => isset($flags[$i]),
            };
            if (! $needed) {
                $hidden[$i] = true;
            }
        }

        return $hidden;
    }

    /**
     * The indexes of the tag characters that spell one of FLAGS behind a black flag; any other tag is text nobody
     * sees. One pass over the name, a few characters looked at for each black flag.
     *
     * @param  list<string>  $chars
     * @return array<int, true>
     */
    private static function flagTags(array $chars): array
    {
        $tags = [];
        foreach ($chars as $i => $char) {
            if ($char === self::BLACK_FLAG && in_array(implode('', array_slice($chars, $i + 1, self::FLAG_LENGTH)), self::FLAGS, true)) {
                for ($at = 1; $at <= self::FLAG_LENGTH; $at++) {
                    $tags[$i + $at] = true;
                }
            }
        }

        return $tags;
    }

    /**
     * U+FE0F after a pictograph, or in a keycap.
     *
     * @param  list<string>  $chars
     */
    private static function selects(array $chars, int $i): bool
    {
        $before = $chars[$i - 1] ?? '';

        return preg_match(self::PICTOGRAPH, $before) === 1
            || (preg_match('/\A[0-9#*]\z/', $before) === 1 && ($chars[$i + 1] ?? '') === self::KEYCAP);
    }

    /**
     * The zero-width joiner between two pictographs, the first one with its selector or skin tone.
     *
     * @param  list<string>  $chars
     */
    private static function joinsEmoji(array $chars, int $i): bool
    {
        $at = $i - 1;
        if (($chars[$at] ?? '') === self::EMOJI_SELECTOR || preg_match(self::SKIN_TONE, $chars[$at] ?? '') === 1) {
            $at--;
        }

        return preg_match(self::PICTOGRAPH, $chars[$at] ?? '') === 1 && preg_match(self::PICTOGRAPH, $chars[$i + 1] ?? '') === 1;
    }

    /** @param  list<string>  $chars */
    private static function afterVirama(array $chars, int $i): bool
    {
        return $i > 0 && IntlChar::getIntPropertyValue($chars[$i - 1], IntlChar::PROPERTY_CANONICAL_COMBINING_CLASS) === self::VIRAMA;
    }

    /**
     * RFC 5892 A.1: the non-joiner between two letters that would join (Joining_Type L or D before, R or D
     * after), marks between them skipped.
     *
     * @param  list<string>  $chars
     */
    private static function breaksCursive(array $chars, int $i): bool
    {
        $type = fn (int $from, int $step): ?int => self::joiningType($chars, $from, $step);

        return in_array($type($i - 1, -1), [IntlChar::JT_LEFT_JOINING, IntlChar::JT_DUAL_JOINING], true)
            && in_array($type($i + 1, 1), [IntlChar::JT_RIGHT_JOINING, IntlChar::JT_DUAL_JOINING], true);
    }

    /** @param  list<string>  $chars */
    private static function joiningType(array $chars, int $from, int $step): ?int
    {
        for ($at = $from; isset($chars[$at]); $at += $step) {
            $type = IntlChar::getIntPropertyValue($chars[$at], IntlChar::PROPERTY_JOINING_TYPE);
            if ($type !== IntlChar::JT_TRANSPARENT) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Is there a combining mark of another writing than the letter it sits on (a Thai vowel on a Latin "e")?
     * Marks every writing shares (the accents of the block U+0300, the Japanese voicing marks) are none.
     */
    public static function hasForeignMark(string $name): bool
    {
        return self::foreignMarks(mb_str_split($name)) !== [];
    }

    /** $name without the marks hasForeignMark() refuses. */
    public static function withoutForeignMarks(string $name): string
    {
        $chars = mb_str_split($name);

        return implode('', array_diff_key($chars, self::foreignMarks($chars)));
    }

    /**
     * The indexes of the marks of another writing, in one pass: a name of a provider can be long.
     *
     * @param  list<string>  $chars
     * @return array<int, true>
     */
    private static function foreignMarks(array $chars): array
    {
        $foreign = [];
        $base = null;
        foreach ($chars as $i => $char) {
            if (preg_match('/\A\p{M}\z/u', $char) !== 1) {
                $base = preg_match('/\A\p{L}\z/u', $char) === 1 ? self::script($char) : null;
            } elseif ($base === null || ! self::belongsTo($char, $base)) {
                $foreign[$i] = true;
            }
        }

        return $foreign;
    }

    /**
     * Is the mark one of the writing $script, or one that every writing uses? The script property alone does not
     * tell: the Arabic vowel signs are "inherited", as the accents are. PCRE reads a script name by the script
     * extensions, which list the writings a shared mark belongs to.
     */
    private static function belongsTo(string $mark, int $script): bool
    {
        if (preg_match(self::SHARED_MARKS, $mark) === 1) {
            return true;
        }
        $name = IntlChar::getPropertyValueName(IntlChar::PROPERTY_SCRIPT, $script, IntlChar::LONG_PROPERTY_NAME);

        return preg_match('/\A\p{'.$name.'}\z/u', $mark) === 1;
    }

    private static function script(string $char): int
    {
        return (int) IntlChar::getIntPropertyValue($char, IntlChar::PROPERTY_SCRIPT);
    }

    /** $name without the accents of Latin, Greek and Cyrillic letters: "josé" becomes "jose". */
    private static function withoutAccents(string $name): string
    {
        $decomposed = Normalizer::normalize($name, Normalizer::FORM_D);
        if ($decomposed === false) {
            return $name;
        }
        $plain = (string) preg_replace('/([\p{Latin}\p{Greek}\p{Cyrillic}])[\x{0300}-\x{036F}\x{1AB0}-\x{1AFF}\x{1DC0}-\x{1DFF}]+/u', '$1', $decomposed);
        $composed = Normalizer::normalize($plain, Normalizer::FORM_C);

        return $composed === false ? $plain : $composed;
    }

    /** Also true for text that is no UTF-8. */
    public static function hasInvisible(string $name): bool
    {
        return preg_match(self::INVISIBLE, $name) !== 0;
    }

    /** $name without what nobody sees, in NFC again: taking a joiner away can leave a letter and its mark apart. */
    public static function withoutInvisible(string $name): string
    {
        $left = (string) preg_replace(self::INVISIBLE, '', $name);
        $composed = Normalizer::normalize($left, Normalizer::FORM_C);

        return $composed === false ? $left : $composed;
    }

    /**
     * The first of $taken that a person can take for $name, or null: the same without case, or one of ICU's
     * confusables (a Cyrillic letter for a Latin one, a digit for a letter). The check of ICU knows no case
     * folding and ext-intl offers no skeleton to fold, so both names are compared in every usual writing: as
     * given, lower, upper, a capital first letter and capitals on every word.
     *
     * With $ignoreAccents (usernames) a name that differs by accents alone is one too.
     *
     * @param  iterable<string>  $taken
     */
    public static function lookAlikeOf(string $name, iterable $taken, bool $ignoreAccents = false): ?string
    {
        // The two ways to write a sequence of DoNotEmit are one name, before an accent is taken off it.
        $fold = function (string $written) use ($ignoreAccents): string {
            $written = DoNotEmit::written($written);

            return $ignoreAccents ? self::withoutAccents($written) : $written;
        };
        $checker = new Spoofchecker;
        $writings = self::writingsOf($fold($name));
        // Two plain names are compared by their skeletons, without asking ICU for every pair: that takes about
        // 0.1 ms a name, too slow for some thousand accounts, and ext-intl offers no skeleton to store.
        $skeletons = preg_match(self::PLAIN, implode('', $writings)) === 1
            ? array_flip(array_map(self::skeleton(...), $writings))
            : null;
        foreach ($taken as $found) {
            $other = $fold($found);
            if ($skeletons !== null && preg_match(self::PLAIN, $other) === 1) {
                foreach (self::writingsOf($other) as $theirs) {
                    if (isset($skeletons[self::skeleton($theirs)])) {
                        return $found;
                    }
                }

                continue;
            }
            foreach (self::writingsOf($other) as $theirs) {
                foreach ($writings as $mine) {
                    if ($mine === $theirs || $checker->areConfusable($mine, $theirs)) {
                        return $found;
                    }
                }
            }
        }

        return null;
    }

    private static function skeleton(string $plain): string
    {
        return strtr($plain, self::PLAIN_SKELETON);
    }

    /** NFKC, every run of white space one space, none at the ends. Invisible characters stay, for a rule to refuse. */
    public static function normalised(string $name): string
    {
        $spaced = trim(preg_replace('/[\s\p{Z}]+/u', ' ', $name) ?? $name);
        if (strlen($spaced) > self::LONGEST_NORMALISED) {
            return $spaced;
        }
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
