<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use Transliterator;

/**
 * The key a folder name is sorted and indexed by (task 21, Spec 16.17 c):
 *
 *  - lower case, without a leading article (der, die, das, the, a, an) when
 *    something follows it: "Der Glasbläser" sorts under G, "A" stays "a";
 *  - umlauts and accents folded to plain letters (ä→a, é→e, ß→ss, ø→o), so
 *    "Ärger" and "Arger" sit together;
 *  - a name that does not start with a letter a–z after that (a digit, a
 *    symbol, another script) gets a leading "#", so that all of them sort
 *    first and form one group, the one "#" in the jump bar stands for.
 *
 * Compared byte by byte (collation "C"), so the order is the same on every
 * server. The first character of a key is the letter of the jump bar: letter().
 */
final class FolderSortKey
{
    /** The group of everything that does not start with a letter. */
    public const OTHER = '#';

    private const ARTICLES = ['der', 'die', 'das', 'the', 'a', 'an'];

    private readonly Transliterator $fold;

    public function __construct()
    {
        $fold = Transliterator::create('NFD; [:Nonspacing Mark:] Remove; Latin-ASCII; NFC');
        $this->fold = $fold ?? throw new \RuntimeException('The ICU transliterator for folding names is missing.');
    }

    public function of(string $name): string
    {
        $key = trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($name)));

        foreach (self::ARTICLES as $article) {
            if (str_starts_with($key, $article.' ') && trim(substr($key, strlen($article) + 1)) !== '') {
                $key = ltrim(substr($key, strlen($article) + 1));
                break;
            }
        }

        $key = $this->fold->transliterate($key);
        $key = $key === false ? mb_strtolower($name) : mb_strtolower($key);

        return preg_match('/^[a-z]/', $key) === 1 ? $key : self::OTHER.$key;
    }

    /** The letter of the jump bar a key belongs to: "a" to "z", or "#". */
    public static function letter(string $key): string
    {
        return preg_match('/^[a-z]/', $key) === 1 ? $key[0] : self::OTHER;
    }
}
