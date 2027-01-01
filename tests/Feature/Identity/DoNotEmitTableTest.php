<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\DoNotEmit;
use App\Identity\NameForm;
use App\Identity\Rules\Username;

/*
| The lists of DoNotEmit against DoNotEmit.txt itself (tests/Fixtures/unicode, Unicode 18.0.0): every row whose
| characters the username rule lets through is in one of the two.
*/

/** @return list<array{string, string}> every row of the file: the sequence and what to write instead */
function doNotEmitRows(): array
{
    $text = static fn (string $codes): string => implode('', array_map(
        static fn (string $code): string => (string) mb_chr((int) hexdec($code)),
        preg_split('/\s+/', trim($codes)) ?: [],
    ));
    $rows = [];
    foreach (file(base_path('tests/Fixtures/unicode/DoNotEmit.txt')) ?: [] as $line) {
        if (str_starts_with($line, '#') || trim($line) === '') {
            continue;
        }
        [$from, $to] = explode(';', $line);
        $rows[] = [$text($from), $text($to)];
    }

    return $rows;
}

/** Could $text be part of a username, were there no list? */
function usernameCharacters(string $text): bool
{
    return preg_match('/\A[\p{Ll}\p{Lo}\p{Lm}\p{Mn}\p{Mc}\p{Nd}._-]+\z/u', $text) === 1
        && mb_strtolower($text) === $text
        && ! NameForm::hasInvisible($text)
        && Normalizer::normalize($text, Normalizer::FORM_C) === $text;
}

it('holds every row of the file a username could carry', function () {
    $rows = doNotEmitRows();
    $missing = [];
    $held = [];
    foreach ($rows as [$from, $to]) {
        if (! usernameCharacters($from)) {
            continue;
        }
        $rewritten = (DoNotEmit::SEQUENCES[$from] ?? null) === $to;
        $refused = in_array($from, DoNotEmit::REFUSED, true);
        if (! $rewritten && ! $refused) {
            $missing[] = bin2hex($from);
        }
        // Written over only into what a username can carry, refused only when it cannot.
        if ($rewritten !== usernameCharacters((string) Normalizer::normalize($to, Normalizer::FORM_C))) {
            $missing[] = 'wrong list: '.bin2hex($from);
        }
        $held[] = $from;
    }

    expect(count($rows))->toBe(334)
        ->and($missing)->toBe([])
        ->and(count($held))->toBe(count(DoNotEmit::SEQUENCES) + count(DoNotEmit::REFUSED));
});

it('lets no username carry a row of the file', function () {
    $taken = [];
    foreach (doNotEmitRows() as [$from]) {
        // Letters in front for a row that starts with a mark: Arabic ones for an Arabic row, so that it is not
        // refused for its writing alone.
        $letters = preg_match('/\A[\x{0600}-\x{06FF}]/u', $from) === 1 ? "\u{0628}\u{0628}\u{0628}" : 'aaa';
        if (usernameCharacters($from) && Username::accepts($letters.$from)) {
            $taken[] = bin2hex($from);
        }
    }

    expect($taken)->toBe([]);
});
