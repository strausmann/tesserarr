<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Support\Arr;

/*
| The framework answers in English wherever lang/de has no line of its own: every English line of the version in
| use has a German one, with the same placeholders.
*/

/** @return array<string, string> */
function frameworkLines(string $directory, string $group): array
{
    $lines = Arr::dot(require "{$directory}/{$group}.php");

    return array_filter($lines, 'is_string');
}

/** @return list<string> */
function placeholders(string $line): array
{
    preg_match_all('/:[a-z_]+/i', $line, $found);
    $unique = array_values(array_unique($found[0]));
    sort($unique);

    return $unique;
}

it('has a German line with the same placeholders for every English one', function (string $group) {
    $root = dirname(__DIR__, 3);
    $english = frameworkLines("{$root}/vendor/laravel/framework/src/Illuminate/Translation/lang/en", $group);
    $german = frameworkLines("{$root}/lang/de", $group);

    expect($english)->not->toBeEmpty()
        ->and(array_values(array_diff(array_keys($english), array_keys($german))))->toBe([]);
    foreach ($english as $key => $line) {
        expect(placeholders($german[$key]))->toBe(placeholders($line), "{$group}.{$key}");
    }
})->with(['auth', 'pagination', 'passwords', 'validation']);
