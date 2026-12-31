<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Support\Arr;

/*
| Every text key app/ names has a string in both languages. A key without one shows itself, and for a
| `validation.*` key the framework answers in English. A key of the framework's rules is in lang/<language>/
| validation.php (German) or in the framework's own file (English). A key ending in "." is completed at run time: some key
| has to start with it. The rules of the framework used by `validate()` alone name no key and are not covered.
*/

/** @return list<string> */
function keysUsedInApp(): array
{
    $keys = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3).'/app', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());
        preg_match_all('/(?:\b__|\btrans|\btrans_choice|\$fail)\(\s*\'([a-z_]+\.[a-z0-9_.]*)\'/', $source, $calls);
        preg_match_all('/\'(validation\.[a-z0-9_.]+)\'/', $source, $rules);
        array_push($keys, ...$calls[1], ...$rules[1]);
    }

    return array_values(array_unique($keys));
}

it('has a string in both languages for every key the application names', function (string $language) {
    $root = dirname(__DIR__, 3);
    $lines = json_decode((string) file_get_contents("{$root}/lang/{$language}.json"), true, flags: JSON_THROW_ON_ERROR);
    $rules = require $language === 'en' ? "{$root}/vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php" : "{$root}/lang/{$language}/validation.php";
    $lines += Arr::dot($rules, 'validation.');
    $used = keysUsedInApp();
    $missing = array_values(array_filter($used, fn (string $key): bool => str_ends_with($key, '.')
        ? array_filter(array_keys($lines), fn (string $line): bool => str_starts_with($line, $key)) === []
        : ! isset($lines[$key])));

    expect(count($used))->toBeGreaterThan(100)
        ->and($used)->toContain('validation.unique', 'validation.required')
        ->and($missing)->toBe([]);
})->with(['en', 'de']);
