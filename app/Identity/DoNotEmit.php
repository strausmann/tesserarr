<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-FileCopyrightText: 2026 Unicode, Inc.
// SPDX-License-Identifier: AGPL-3.0-or-later AND Unicode-3.0

declare(strict_types=1);

namespace App\Identity;

use Normalizer;

/**
 * Sequences the Unicode Standard says not to write, because they are drawn like something that has a form of its
 * own. A name made of them could be taken for another one, and neither NFC nor the confusables of ICU tell.
 *
 * - SEQUENCES and REFUSED: DoNotEmit.txt of the Unicode Character Database 18.0.0, every row a username could
 *   carry (DoNotEmitTableTest holds the two lists to the file). SEQUENCES (the sequence => what to write
 *   instead) is written over; REFUSED has no such form.
 * - Khmer: an orthographic syllable has one dependent vowel sign at most (Core Specification, "Khmer", ordering
 *   of syllable components). Two of them on one consonant are drawn like a third (U+17C1 U+17B8 like U+17BE).
 */
final class DoNotEmit
{
    /**
     * Bytes up to which a name is rewritten: more than a username of 64 characters takes. The passes grow with the
     * length of a chain of sequences, and the sign-in form rewrites before anybody is known.
     */
    public const LONGEST_REWRITTEN = 512;

    private const ASCII = '/\A[\x00-\x7F]*\z/';

    /** Two dependent vowel signs with no letter between them. */
    private const KHMER_VOWELS = '/([\x{17B6}-\x{17C5}])((?:(?![\x{17B6}-\x{17C5}])\p{M})*)[\x{17B6}-\x{17C5}]/u';

    /** The two pairs that are drawn like one sign of their own. */
    private const KHMER_PAIRS = ["\u{17C1}\u{17B8}" => "\u{17BE}", "\u{17C1}\u{17B6}" => "\u{17C4}"];

    /** @var array<string, string> */
    public const SEQUENCES = [
        "\u{0905}\u{0946}" => "\u{0904}",
        "\u{0905}\u{093E}" => "\u{0906}",
        "\u{0930}\u{094D}\u{0907}" => "\u{0908}",
        "\u{0909}\u{0941}" => "\u{090A}",
        "\u{090F}\u{0945}" => "\u{090D}",
        "\u{090F}\u{0946}" => "\u{090E}",
        "\u{090F}\u{0947}" => "\u{0910}",
        "\u{0905}\u{0949}" => "\u{0911}",
        "\u{0906}\u{0945}" => "\u{0911}",
        "\u{0905}\u{094A}" => "\u{0912}",
        "\u{0906}\u{0946}" => "\u{0912}",
        "\u{0905}\u{094B}" => "\u{0913}",
        "\u{0906}\u{0947}" => "\u{0913}",
        "\u{0905}\u{094C}" => "\u{0914}",
        "\u{0906}\u{0948}" => "\u{0914}",
        "\u{0905}\u{0945}" => "\u{0972}",
        "\u{0905}\u{093A}" => "\u{0973}",
        "\u{0905}\u{093B}" => "\u{0974}",
        "\u{0906}\u{093A}" => "\u{0974}",
        "\u{0905}\u{094F}" => "\u{0975}",
        "\u{0905}\u{0956}" => "\u{0976}",
        "\u{0905}\u{0957}" => "\u{0977}",
        "\u{0916}\u{094D}\u{093E}" => "\u{0916}",
        "\u{0917}\u{094D}\u{093E}" => "\u{0917}",
        "\u{0918}\u{094D}\u{093E}" => "\u{0918}",
        "\u{091A}\u{094D}\u{093E}" => "\u{091A}",
        "\u{091C}\u{094D}\u{093E}" => "\u{091C}",
        "\u{091D}\u{094D}\u{093E}" => "\u{091D}",
        "\u{091E}\u{094D}\u{093E}" => "\u{091E}",
        "\u{0923}\u{094D}\u{093E}" => "\u{0923}",
        "\u{0924}\u{094D}\u{093E}" => "\u{0924}",
        "\u{0925}\u{094D}\u{093E}" => "\u{0925}",
        "\u{0927}\u{094D}\u{093E}" => "\u{0927}",
        "\u{0928}\u{094D}\u{093E}" => "\u{0928}",
        "\u{0929}\u{094D}\u{093E}" => "\u{0929}",
        "\u{092A}\u{094D}\u{093E}" => "\u{092A}",
        "\u{092C}\u{094D}\u{093E}" => "\u{092C}",
        "\u{092D}\u{094D}\u{093E}" => "\u{092D}",
        "\u{092E}\u{094D}\u{093E}" => "\u{092E}",
        "\u{092F}\u{094D}\u{093E}" => "\u{092F}",
        "\u{0932}\u{094D}\u{093E}" => "\u{0932}",
        "\u{0935}\u{094D}\u{093E}" => "\u{0935}",
        "\u{0936}\u{094D}\u{093E}" => "\u{0936}",
        "\u{0937}\u{094D}\u{093E}" => "\u{0937}",
        "\u{0938}\u{094D}\u{093E}" => "\u{0938}",
        "\u{0916}\u{093C}\u{094D}\u{093E}" => "\u{0959}",
        "\u{0917}\u{093C}\u{094D}\u{093E}" => "\u{095A}",
        "\u{091C}\u{093C}\u{094D}\u{093E}" => "\u{095B}",
        "\u{092F}\u{093C}\u{094D}\u{093E}" => "\u{095F}",
        "\u{0979}\u{094D}\u{093E}" => "\u{0979}",
        "\u{097A}\u{094D}\u{093E}" => "\u{097A}",
        "\u{097B}\u{094D}\u{093E}" => "\u{097B}",
        "\u{097C}\u{094D}\u{093E}" => "\u{097C}",
        "\u{097E}\u{094D}\u{093E}" => "\u{097E}",
        "\u{097F}\u{094D}\u{093E}" => "\u{097F}",
        "\u{0915}\u{094D}\u{091A}\u{094D}\u{093E}" => "\u{0915}\u{094D}\u{091A}",
        "\u{0915}\u{094D}\u{0937}\u{094D}\u{093E}" => "\u{0915}\u{094D}\u{0937}",
        "\u{0924}\u{094D}\u{0924}\u{094D}\u{093E}" => "\u{0924}\u{094D}\u{0924}",
        "\u{0928}\u{094D}\u{0924}\u{094D}\u{093E}" => "\u{0928}\u{094D}\u{0924}",
        "\u{0985}\u{09BE}" => "\u{0986}",
        "\u{098B}\u{09C3}" => "\u{09E0}",
        "\u{098C}\u{09E2}" => "\u{09E1}",
        "\u{0A05}\u{0A3E}" => "\u{0A06}",
        "\u{0A72}\u{0A3F}" => "\u{0A07}",
        "\u{0A72}\u{0A40}" => "\u{0A08}",
        "\u{0A73}\u{0A41}" => "\u{0A09}",
        "\u{0A73}\u{0A42}" => "\u{0A0A}",
        "\u{0A72}\u{0A47}" => "\u{0A0F}",
        "\u{0A05}\u{0A48}" => "\u{0A10}",
        "\u{0A73}\u{0A4B}" => "\u{0A13}",
        "\u{0A05}\u{0A4C}" => "\u{0A14}",
        "\u{0A85}\u{0ABE}" => "\u{0A86}",
        "\u{0A85}\u{0AC5}" => "\u{0A8D}",
        "\u{0A85}\u{0AC7}" => "\u{0A8F}",
        "\u{0A85}\u{0AC8}" => "\u{0A90}",
        "\u{0A85}\u{0AC9}" => "\u{0A91}",
        "\u{0A85}\u{0ACB}" => "\u{0A93}",
        "\u{0A85}\u{0ABE}\u{0AC5}" => "\u{0A93}",
        "\u{0A85}\u{0ACC}" => "\u{0A94}",
        "\u{0A85}\u{0ABE}\u{0AC8}" => "\u{0A94}",
        "\u{0AC5}\u{0ABE}" => "\u{0AC9}",
        "\u{0B05}\u{0B3E}" => "\u{0B06}",
        "\u{0B0F}\u{0B57}" => "\u{0B10}",
        "\u{0B13}\u{0B57}" => "\u{0B14}",
        "\u{0B85}\u{0BC2}" => "\u{0B86}",
        "\u{0C12}\u{0C55}" => "\u{0C13}",
        "\u{0C12}\u{0C4C}" => "\u{0C14}",
        "\u{0C3F}\u{0C55}" => "\u{0C40}",
        "\u{0C46}\u{0C55}" => "\u{0C47}",
        "\u{0C4A}\u{0C55}" => "\u{0C4B}",
        "\u{0C89}\u{0CBE}" => "\u{0C8A}",
        "\u{0C92}\u{0CCC}" => "\u{0C94}",
        "\u{0C8B}\u{0CBE}" => "\u{0CE0}",
        "\u{0D07}\u{0D57}" => "\u{0D08}",
        "\u{0D09}\u{0D57}" => "\u{0D0A}",
        "\u{0D0E}\u{0D46}" => "\u{0D10}",
        "\u{0D12}\u{0D3E}" => "\u{0D13}",
        "\u{0D12}\u{0D57}" => "\u{0D14}",
        "\u{0D85}\u{0DCF}" => "\u{0D86}",
        "\u{0D85}\u{0DD0}" => "\u{0D87}",
        "\u{0D85}\u{0DD1}" => "\u{0D88}",
        "\u{0D8B}\u{0DDF}" => "\u{0D8C}",
        "\u{0D8D}\u{0DD8}" => "\u{0D8E}",
        "\u{0D8F}\u{0DDF}" => "\u{0D90}",
        "\u{0D91}\u{0DCA}" => "\u{0D92}",
        "\u{0D91}\u{0DD9}" => "\u{0D93}",
        "\u{0D94}\u{0DDF}" => "\u{0D96}",
        "\u{11005}\u{11038}" => "\u{11006}",
        "\u{1100B}\u{1103E}" => "\u{1100C}",
        "\u{1100F}\u{11042}" => "\u{11010}",
        "\u{1118D}\u{111BC}" => "\u{1118E}",
        "\u{111C4}" => "\u{1118F}\u{11180}",
        "\u{11680}\u{116AD}" => "\u{11681}",
        "\u{11686}\u{116B2}" => "\u{11687}",
        "\u{11680}\u{116B4}" => "\u{11688}",
        "\u{11680}\u{116B5}" => "\u{11689}",
        "\u{11200}\u{1122C}" => "\u{11201}",
        "\u{11240}\u{1122E}" => "\u{11202}",
        "\u{11206}\u{1122C}" => "\u{11203}",
        "\u{11200}\u{11231}" => "\u{11205}",
        "\u{11200}\u{11233}" => "\u{11207}",
        "\u{11200}\u{1122C}\u{11231}" => "\u{11207}",
        "\u{1122C}\u{11230}" => "\u{11232}",
        "\u{1122C}\u{11231}" => "\u{11233}",
        "\u{112B0}\u{112E0}" => "\u{112B1}",
        "\u{112B0}\u{112E5}" => "\u{112B6}",
        "\u{112B0}\u{112E6}" => "\u{112B7}",
        "\u{112B0}\u{112E7}" => "\u{112B8}",
        "\u{112B0}\u{112E8}" => "\u{112B9}",
        "\u{11481}\u{114B0}" => "\u{11482}",
        "\u{114AA}\u{114B5}" => "\u{11489}",
        "\u{114AA}\u{114B6}" => "\u{1148A}",
        "\u{1148B}\u{114BA}" => "\u{1148C}",
        "\u{1148D}\u{114BA}" => "\u{1148E}",
        "\u{11600}\u{11639}" => "\u{1160A}",
        "\u{11600}\u{1163A}" => "\u{1160B}",
        "\u{11601}\u{11639}" => "\u{1160C}",
        "\u{11601}\u{1163A}" => "\u{1160D}",
        "\u{0953}" => "\u{0300}",
        "\u{0954}" => "\u{0301}",
        "\u{0BB8}\u{0BCD}\u{0BB0}\u{0BC0}" => "\u{0BB6}\u{0BCD}\u{0BB0}\u{0BC0}",
        "\u{17A3}" => "\u{17A2}",
        "\u{17A4}" => "\u{17A2}\u{17B6}",
        // Dotless_Form
        "\u{0131}\u{0307}" => "\u{0069}\u{0307}",
        "\u{0237}\u{0307}" => "\u{006A}\u{0307}",
        // Precomposed_Form
        "\u{0062}\u{0334}" => "\u{1D6C}",
        "\u{0064}\u{0334}" => "\u{1D6D}",
        "\u{0066}\u{0334}" => "\u{1D6E}",
        "\u{006C}\u{0334}" => "\u{026B}",
        "\u{006D}\u{0334}" => "\u{1D6F}",
        "\u{006E}\u{0334}" => "\u{1D70}",
        "\u{0070}\u{0334}" => "\u{1D71}",
        "\u{0072}\u{0334}" => "\u{1D72}",
        "\u{0073}\u{0334}" => "\u{1D74}",
        "\u{0074}\u{0334}" => "\u{1D75}",
        "\u{007A}\u{0334}" => "\u{1D76}",
        "\u{0279}\u{0334}" => "\u{AB68}",
        "\u{027E}\u{0334}" => "\u{1D73}",
        "\u{02E1}\u{0334}" => "\u{AB5E}",
        "\u{0062}\u{0321}" => "\u{1D80}",
        "\u{0063}\u{0321}" => "\u{A794}",
        "\u{0064}\u{0321}" => "\u{1D81}",
        "\u{0066}\u{0321}" => "\u{1D82}",
        "\u{0068}\u{0321}" => "\u{A795}",
        "\u{006B}\u{0321}" => "\u{1D84}",
        "\u{006C}\u{0321}" => "\u{1D85}",
        "\u{006D}\u{0321}" => "\u{1D86}",
        "\u{006E}\u{0321}" => "\u{1D87}",
        "\u{0070}\u{0321}" => "\u{1D88}",
        "\u{0072}\u{0321}" => "\u{1D89}",
        "\u{0073}\u{0321}" => "\u{1D8A}",
        "\u{0074}\u{0321}" => "\u{01AB}",
        "\u{0076}\u{0321}" => "\u{1D8C}",
        "\u{0078}\u{0321}" => "\u{1D8D}",
        "\u{007A}\u{0321}" => "\u{1D8E}",
        "\u{014B}\u{0321}" => "\u{1DF14}",
        "\u{0261}\u{0321}" => "\u{1D83}",
        "\u{026C}\u{0321}" => "\u{1DF13}",
        "\u{0279}\u{0321}" => "\u{1DF15}",
        "\u{027E}\u{0321}" => "\u{1DF16}",
        "\u{0283}\u{0321}" => "\u{1D8B}",
        "\u{0292}\u{0321}" => "\u{1DF18}",
        "\u{02A4}\u{0321}" => "\u{1DF12}",
        "\u{02A7}\u{0321}" => "\u{1DF17}",
        "\u{02E1}\u{0321}" => "\u{1DAA}",
        "\u{1D57}\u{0321}" => "\u{1DB5}",
        "\u{0061}\u{0322}" => "\u{1D8F}",
        "\u{0063}\u{0322}" => "\u{1DF1D}",
        "\u{0064}\u{0322}" => "\u{0256}",
        "\u{0065}\u{0322}" => "\u{1D92}",
        "\u{0069}\u{0322}" => "\u{1D96}",
        "\u{006C}\u{0322}" => "\u{026D}",
        "\u{006E}\u{0322}" => "\u{0273}",
        "\u{006F}\u{0322}" => "\u{1DF1B}",
        "\u{0072}\u{0322}" => "\u{027D}",
        "\u{0074}\u{0322}" => "\u{0288}",
        "\u{0075}\u{0322}" => "\u{1D99}",
        "\u{007A}\u{0322}" => "\u{0290}",
        "\u{01AD}\u{0322}" => "\u{1DF09}",
        "\u{01C3}\u{0322}" => "\u{1DF0A}",
        "\u{0251}\u{0322}" => "\u{1D90}",
        "\u{0254}\u{0322}" => "\u{1D97}",
        "\u{0257}\u{0322}" => "\u{1D91}",
        "\u{0259}\u{0322}" => "\u{1D95}",
        "\u{025B}\u{0322}" => "\u{1D93}",
        "\u{025C}\u{0322}" => "\u{1D94}",
        "\u{0268}\u{0322}" => "\u{1DF1A}",
        "\u{026C}\u{0322}" => "\u{A78E}",
        "\u{026E}\u{0322}" => "\u{1DF05}",
        "\u{027A}\u{0322}" => "\u{1DF08}",
        "\u{0283}\u{0322}" => "\u{1D98}",
        "\u{0292}\u{0322}" => "\u{1D9A}",
        "\u{02A3}\u{0322}" => "\u{AB66}",
        "\u{02A4}\u{0322}" => "\u{1DF19}",
        "\u{02A6}\u{0322}" => "\u{AB67}",
        "\u{02A7}\u{0322}" => "\u{1DF1C}",
        "\u{02B3}\u{0322}" => "\u{107A8}",
        "\u{02E1}\u{0322}" => "\u{1DA9}",
        "\u{1D48}\u{0322}" => "\u{1078B}",
        "\u{1D57}\u{0322}" => "\u{107AF}",
        "\u{1DBB}\u{0322}" => "\u{1DBC}",
        "\u{207F}\u{0322}" => "\u{1DAF}",
        "\u{10787}\u{0322}" => "\u{10788}",
        "\u{1078C}\u{0322}" => "\u{1078D}",
        "\u{1079B}\u{0322}" => "\u{1079D}",
        "\u{1079E}\u{0322}" => "\u{1079F}",
        "\u{107A6}\u{0322}" => "\u{107A7}",
        "\u{107AC}\u{0322}" => "\u{107AD}",
        // Hamza_Form
        "\u{0649}\u{0654}" => "\u{0626}",
        // Arabic_Tashkil
        "\u{064E}\u{064E}" => "\u{064B}",
        "\u{0650}\u{0650}" => "\u{064D}",
        // Deprecated
        "\u{0673}" => "\u{0627}\u{065F}",
        "\u{0F77}" => "\u{0FB2}\u{0F71}\u{0F80}",
        "\u{0F79}" => "\u{0FB3}\u{0F71}\u{0F80}",
        // Preferred_Spelling
        "\u{0675}" => "\u{0674}\u{0627}",
        "\u{0676}" => "\u{0674}\u{0648}",
        "\u{0677}" => "\u{0674}\u{06C7}",
        "\u{0678}" => "\u{0674}\u{0649}",
    ];

    /**
     * Rows whose preferred form no username can carry (a sign, or a letter the pattern of the rule does not
     * know): nothing is rewritten, the username rule refuses them.
     *
     * @var list<string>
     */
    public const REFUSED = [
        // Khmer: the preferred form is a symbol
        "\u{17E8}\u{17D3}",
        // Preferred_Spelling
        "\u{0140}",
        // Deprecated
        "\u{0149}",
        // Precomposed_Form
        "\u{0071}\u{0321}",
        "\u{00F0}\u{0321}",
        "\u{0127}\u{0321}",
        "\u{01E5}\u{0321}",
        "\u{0257}\u{0321}",
        "\u{0262}\u{0321}",
        "\u{0263}\u{0321}",
        "\u{0278}\u{0321}",
        "\u{027D}\u{0321}",
        "\u{0280}\u{0321}",
        "\u{0281}\u{0321}",
        "\u{028B}\u{0321}",
        "\u{0295}\u{0321}",
        "\u{02A3}\u{0321}",
        "\u{02A6}\u{0321}",
        "\u{02B0}\u{0321}",
        "\u{02E2}\u{0321}",
        "\u{03B2}\u{0321}",
        "\u{03B8}\u{0321}",
        "\u{03C7}\u{0321}",
        "\u{1D48}\u{0321}",
        "\u{1DBB}\u{0321}",
        "\u{207F}\u{0321}",
        "\u{1DB4}\u{0322}",
        "\u{1DBE}\u{0322}",
        "\u{1078A}\u{0322}",
        "\u{107AE}\u{0322}",
    ];

    /** Does $name hold a sequence of the table, or two Khmer vowel signs on one letter? */
    public static function in(string $name): bool
    {
        if (preg_match(self::ASCII, $name) === 1) {
            return false;
        }
        if (strtr($name, self::SEQUENCES) !== $name || preg_match(self::KHMER_VOWELS, $name) === 1) {
            return true;
        }
        foreach (self::REFUSED as $sequence) {
            if (str_contains($name, $sequence)) {
                return true;
            }
        }

        return false;
    }

    /**
     * $name with every sequence replaced by what stands for the same thing: the one form of a name, whichever
     * way it is typed (Username::normalise()). Nothing is taken away: what has no such form stays, for the
     * username rule to refuse.
     */
    public static function written(string $name): string
    {
        return self::settle($name, false);
    }

    /**
     * written(), and of two Khmer vowel signs the second one taken away: for a name nobody typed (from a
     * sign-in provider).
     */
    public static function preferred(string $name): string
    {
        return self::settle($name, true);
    }

    /**
     * A replacement and the character behind it can make the next sequence, so it is replaced until nothing
     * changes. Every row makes the text shorter or writes characters that no row turns back, so the text settles;
     * the loop is bounded by the length of the name besides. A pass is linear, and only a short text is taken:
     * longer than LONGEST_REWRITTEN it is returned as it is, for the username rule to refuse.
     * The result is in NFC.
     */
    private static function settle(string $name, bool $dropVowels): string
    {
        // No row and no vowel sign is ASCII: most names are.
        if (strlen($name) > self::LONGEST_REWRITTEN || preg_match(self::ASCII, $name) === 1) {
            return $name;
        }
        for ($passes = mb_strlen($name); $passes >= 0; $passes--) {
            $next = strtr(strtr($name, self::SEQUENCES), self::KHMER_PAIRS);
            if ($dropVowels) {
                // What is left of two vowel signs: the first one stays.
                $next = (string) preg_replace(self::KHMER_VOWELS, '$1$2', $next);
            }
            $composed = Normalizer::normalize($next, Normalizer::FORM_C);
            $next = $composed === false ? $next : $composed;
            if ($next === $name) {
                break;
            }
            $name = $next;
        }

        return $name;
    }
}
