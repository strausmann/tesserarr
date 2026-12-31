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
