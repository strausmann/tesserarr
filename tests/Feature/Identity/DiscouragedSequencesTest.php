<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\DoNotEmit;
use App\Identity\Rules\Username;
use App\Identity\UsernameDeriver;

/*
| Sequences Unicode says not to write are drawn like something that has a form of its own: no username has one,
| and a name from a provider is written the preferred way.
*/

function usernameRefused(string $value): bool
{
    return validator(['username' => $value], ['username' => [new Username]])->fails();
}

it('refuses a username written the discouraged way and takes the preferred one', function (string $written, string $preferred) {
    $name = "\u{0995}".$written;

    expect(usernameRefused("aa{$written}"))->toBeTrue()
        ->and(usernameRefused($written.$written.$written))->toBeTrue()
        ->and(app(UsernameDeriver::class)->derive($preferred.$preferred.$preferred))->toBe($preferred.$preferred.$preferred)
        ->and(app(UsernameDeriver::class)->derive($written.$written.$written))->toBe($preferred.$preferred.$preferred);
})->with([
    'Sinhala letter and aela-pilla' => ["\u{0D85}\u{0DCF}", "\u{0D86}"],
    'Devanagari letter and matra' => ["\u{0905}\u{093E}", "\u{0906}"],
    'Bengali letter and matra' => ["\u{0985}\u{09BE}", "\u{0986}"],
    'Tamil letter and length mark' => ["\u{0B92}\u{0BD7}", "\u{0B94}"],
]);

it('refuses two dependent vowel signs on one Khmer consonant', function (string $signs, string $preferred) {
    $ka = "\u{1780}";
    $name = $ka.$ka.$ka.$signs;

    expect(usernameRefused($name))->toBeTrue()
        ->and(app(UsernameDeriver::class)->derive($name))->toBe($ka.$ka.$ka.$preferred)
        ->and(usernameRefused($ka.$ka.$ka.$preferred))->toBeFalse();
})->with([
    'drawn as U+17BE' => ["\u{17C1}\u{17B8}", "\u{17BE}"],
    'drawn as U+17C4' => ["\u{17C1}\u{17B6}", "\u{17C4}"],
    'any other two' => ["\u{17B6}\u{17B7}", "\u{17B6}"],
    'with a sign between' => ["\u{17B6}\u{17C6}\u{17B7}", "\u{17B6}\u{17C6}"],
    'three' => ["\u{17B6}\u{17B7}\u{17B8}", "\u{17B6}"],
]);

it('keeps one vowel sign on each of two consonants', function () {
    expect(usernameRefused("\u{1780}\u{17B6}\u{1780}\u{17B7}"))->toBeFalse()
        ->and(usernameRefused("\u{1780}\u{17D2}\u{1798}\u{17C2}\u{179A}"))->toBeFalse();
});

it('has a preferred form without a discouraged sequence for every entry', function () {
    foreach (DoNotEmit::SEQUENCES as $written => $preferred) {
        expect(DoNotEmit::in((string) $written))->toBeTrue()
            ->and(DoNotEmit::in(DoNotEmit::preferred((string) $written)))->toBeFalse();
    }
});

it('writes a chain of sequences the preferred way to its end', function (string $written, string $preferred) {
    $name = "\u{0915}\u{0915}\u{0915}".$written;

    expect(DoNotEmit::preferred($written))->toBe($preferred)
        ->and(app(UsernameDeriver::class)->derive($name))->toBe("\u{0915}\u{0915}\u{0915}".$preferred);
})->with([
    'letter, matra, candra e' => ["\u{0905}\u{093E}\u{0945}", "\u{0911}"],
    'letter, matra, short e' => ["\u{0905}\u{093E}\u{0946}", "\u{0912}"],
    'letter, matra, e' => ["\u{0905}\u{093E}\u{0947}", "\u{0913}"],
]);

/** @return list<string> every character a row of the table writes or prefers */
function sequenceCharacters(): array
{
    $all = implode('', array_merge(array_keys(DoNotEmit::SEQUENCES), array_values(DoNotEmit::SEQUENCES)));

    return array_values(array_unique(mb_str_split($all)));
}

/**
 * Every two characters of the table, every row with one of them in front and behind, and for the writings with
 * vowel signs (from U+0900) every three of one block of 128 code points: a row is of one writing there.
 *
 * @return Generator<int, string>
 */
function sequenceCombinations(): Generator
{
    $chars = sequenceCharacters();
    foreach ($chars as $a) {
        foreach ($chars as $b) {
            yield $a.$b;
        }
    }
    foreach (array_keys(DoNotEmit::SEQUENCES) as $row) {
        foreach ($chars as $c) {
            yield $row.$c;
            yield $c.$row;
        }
    }
    $writings = [];
    foreach ($chars as $char) {
        if (mb_ord($char) >= 0x0900 && mb_ord($char) < 0x10000) {
            $writings[intdiv(mb_ord($char), 128)][] = $char;
        }
    }
    foreach ($writings as $own) {
        foreach ($own as $a) {
            foreach ($own as $b) {
                foreach ($own as $c) {
                    yield $a.$b.$c;
                }
            }
        }
    }
}

/** A sequence that has another form is still in $name: one without (REFUSED) may stay. */
function leftToWrite(string $name): bool
{
    return DoNotEmit::in($name) && array_filter(DoNotEmit::REFUSED, fn (string $row): bool => str_contains($name, $row)) === [];
}

it('has a preferred form in NFC without a sequence for every combination of the table', function () {
    $left = [];
    foreach (sequenceCombinations() as $written) {
        $preferred = DoNotEmit::preferred($written);
        if (leftToWrite($preferred) || DoNotEmit::preferred($preferred) !== $preferred || ! Normalizer::isNormalized($preferred, Normalizer::FORM_C)) {
            $left[] = bin2hex($written);
        }
    }

    expect(array_slice($left, 0, 5))->toBe([]);
});

it('derives only names the username rule takes, from every combination of the table', function () {
    $deriver = app(UsernameDeriver::class);
    $refused = [];
    foreach (sequenceCombinations() as $written) {
        if (! Username::accepts($deriver->base($written))) {
            $refused[] = bin2hex($written);
        }
    }

    expect(array_slice($refused, 0, 5))->toBe([]);
});
