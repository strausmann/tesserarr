<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\NameForm;
use App\Identity\Rules\DisplayName;
use App\Identity\Rules\Username;
use App\Identity\UsernameDeriver;

/*
| Writings whose vowel signs take room of their own (\p{Mc}) make usernames like any other, and the three subdivision
| flags are names too. Each only as a valid sequence: the rules against look-alikes and hidden text stay.
*/

function nameRefused(string $value, object $rule): bool
{
    return validator(['name' => $value], ['name' => [$rule]])->fails();
}

/** A black flag, the tag characters that spell $letters and, unless left open, the closing tag. */
function tagFlag(string $letters, bool $closed = true): string
{
    $tags = implode('', array_map(fn (string $letter): string => mb_chr(0xE0000 + ord($letter)), str_split($letters)));

    return "\u{1F3F4}".$tags.($closed ? "\u{E007F}" : '');
}

it('takes a username with the spacing marks of its own writing', function (string $name) {
    expect(nameRefused($name, new Username))->toBeFalse()
        ->and(app(UsernameDeriver::class)->derive($name))->toBe($name);
})->with([
    'Bengali' => "\u{09AC}\u{09BE}\u{0982}\u{09B2}\u{09BE}",
    'Tamil' => "\u{0BA4}\u{0BAE}\u{0BBF}\u{0BB4}\u{0BCB}",
    'Khmer' => "\u{1781}\u{17D2}\u{1798}\u{17C2}\u{179A}",
    'Burmese' => "\u{1019}\u{103C}\u{1014}\u{103A}\u{1019}\u{102C}",
]);

it('refuses a spacing mark that stands on no letter of its writing', function (string $name) {
    expect(nameRefused($name, new Username))->toBeTrue();
})->with([
    'at the start' => "\u{09BE}\u{09AC}\u{09AC}",
    'on a Latin letter' => "ali\u{09BE}ce",
    'on a letter of another writing' => "\u{0BA4}\u{09BE}\u{0BA4}",
    'after a digit' => "ab1\u{09BE}",
    'after a dot' => "\u{09AC}\u{09AC}.\u{09BE}",
]);

it('takes the flags of England, Scotland and Wales in a display name', function (string $region) {
    $name = 'Sam '.tagFlag($region);

    expect(nameRefused($name, new DisplayName))->toBeFalse()
        ->and(NameForm::withoutHidden($name))->toBe($name)
        ->and(nameRefused($name, new Username))->toBeTrue();
})->with(['gbeng', 'gbsct', 'gbwls']);

it('refuses tags that spell no such flag', function (string $name) {
    expect(nameRefused($name, new DisplayName))->toBeTrue()
        ->and(NameForm::hasHidden(NameForm::withoutHidden($name)))->toBeFalse();
})->with([
    'another word behind a flag' => 'Sam '.tagFlag('admin'),
    'no closing tag' => 'Sam '.tagFlag('gbeng', closed: false),
    'no flag in front' => 'Sam'.mb_substr(tagFlag('gbeng'), 1),
    'more after a flag' => 'Sam '.tagFlag('gbeng').mb_substr(tagFlag('gbeng'), 1),
    'the closing tag alone' => "Sam \u{1F3F4}\u{E007F}",
    'the language tag' => "Sam \u{E0001}",
]);
