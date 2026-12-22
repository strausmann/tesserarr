<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Tests\Support\Sweep\Forms;

/*
| The forms the plain-text sweep looks for (task 23a). A form that is wrong
| makes the sweep blind in one of three alignments without a sign, so each
| alignment is tested against the Base64 of a text with something before and
| after it, which is how it sits in a stored session.
*/

const FORMS_ADDRESS = 'sweep-abc123xyz0@example.invalid';

it('finds the address in the Base64 of text around it, whatever the alignment', function (int $prefix, int $suffix) {
    $stored = base64_encode(str_repeat('p', $prefix).FORMS_ADDRESS.str_repeat('s', $suffix));

    expect(Forms::foundIn($stored, FORMS_ADDRESS))->toBe(["base64+{$prefix}"]);
})->with(function () {
    foreach ([0, 1, 2] as $prefix) {
        foreach ([0, 1, 2, 5] as $suffix) {
            yield "prefix {$prefix}, suffix {$suffix}" => [$prefix, $suffix];
        }
    }
});

it('finds the address in the Base64 of a JSON session whatever the length of the text before it', function () {
    foreach (range(0, 8) as $before) {
        $json = json_encode(['_old_input' => ['x' => str_repeat('a', $before), 'email' => FORMS_ADDRESS]]);

        expect(Forms::foundIn(base64_encode((string) $json), FORMS_ADDRESS))->not->toBe([], "{$before} characters before");
    }
});

it('does not find the address in Base64 of something else, or in a different case of the Base64', function () {
    $stored = base64_encode('prefix other-address@example.invalid suffix');

    expect(Forms::foundIn($stored, FORMS_ADDRESS))->toBe([])
        ->and(Forms::foundIn(strtolower(base64_encode('p'.FORMS_ADDRESS.'s')), FORMS_ADDRESS))->toBe([]);
});

it('finds the plain and the URL-encoded address in any case', function () {
    expect(Forms::foundIn('mail to '.strtoupper(FORMS_ADDRESS).'.', FORMS_ADDRESS))->toBe(['plain'])
        ->and(Forms::foundIn('?email='.rawurlencode(FORMS_ADDRESS), FORMS_ADDRESS))->toBe(['url-encoded'])
        ->and(Forms::foundIn('?email='.strtolower(rawurlencode(FORMS_ADDRESS)), FORMS_ADDRESS))->toBe(['url-encoded']);
});

it('names a plain form only once when URL-encoding changes nothing', function () {
    expect(array_keys(Forms::of('SweepPersonAbcdefghij')))->toContain('plain')->not->toContain('url-encoded')
        ->and(array_keys(Forms::of(FORMS_ADDRESS)))->toBe(['plain', 'url-encoded', 'base64+0', 'base64+1', 'base64+2']);
});
