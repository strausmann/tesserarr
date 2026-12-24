<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Support\PageParameter;

it('answers a page number with a page that exists', function (mixed $raw, int $page) {
    // 31 entries, 25 to a page: two pages.
    expect(PageParameter::page($raw, 31, 25))->toBe($page);
})->with([
    'the first' => ['1', 1],
    'the second' => ['2', 2],
    'behind the end' => ['3', 2],
    'far behind the end' => ['99999999999999999999', 2],
    'the largest integer' => ['9223372036854775807', 2],
    'zero' => ['0', 1],
    'negative' => ['-3', 1],
    'a word' => ['abc', 1],
    'a fraction' => ['1.5', 1],
    'an exponent' => ['1e3', 1],
    'empty' => ['', 1],
    'absent' => [null, 1],
    'a list' => [['2'], 1],
]);

it('answers an empty list with the first page', function () {
    expect(PageParameter::page('4', 0, 25))->toBe(1);
});

it('answers a cursor with the id it names, and anything else with none', function (mixed $raw, ?int $id) {
    expect(PageParameter::cursor($raw))->toBe($id);
})->with([
    'an id' => ['42', 42],
    'the largest integer' => ['9223372036854775807', 9223372036854775807],
    'beyond the largest integer' => ['9223372036854775808', null],
    'zero' => ['0', null],
    'negative' => ['-4', null],
    'a word' => ['abc', null],
    'a fraction' => ['1.5', null],
    'empty' => ['', null],
    'absent' => [null, null],
]);
