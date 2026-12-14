<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Placeholders of the lang files are written `:name`, as in Laravel and in
| resources/js/lib/i18n.ts. `{name}` is never replaced: the page shows it as it
| is ("Neue {kind}-Verbindung"), and the unit tests of the pages cannot see it,
| because they get the keys back (found in the browser run of task 19, review fix 1).
*/

it('writes the placeholders of the connections and status texts as :name, the same in both languages', function () {
    $en = json_decode((string) file_get_contents(__DIR__.'/../../../lang/en.json'), true, 512, JSON_THROW_ON_ERROR);
    $de = json_decode((string) file_get_contents(__DIR__.'/../../../lang/de.json'), true, 512, JSON_THROW_ON_ERROR);
    $bad = [];

    foreach ($en as $key => $text) {
        if (! str_starts_with($key, 'connections.') && ! str_starts_with($key, 'status.') && $key !== 'confirmation.action.connection_address') {
            continue;
        }
        foreach ([$text, $de[$key] ?? ''] as $value) {
            if (preg_match('/\{\w+\}/', $value) === 1) {
                $bad[] = $key;
            }
        }
        preg_match_all('/:(\w+)/', $text, $a);
        preg_match_all('/:(\w+)/', $de[$key] ?? '', $b);
        if (isset($de[$key]) && array_values(array_unique($a[1])) !== array_values(array_unique($b[1]))) {
            $bad[] = $key.' (placeholders differ)';
        }
    }

    expect($bad)->toBe([]);
});
