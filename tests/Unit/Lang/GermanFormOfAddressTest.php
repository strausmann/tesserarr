<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| The German interface addresses the reader as "du". A text in the formal form ("Versuchen Sie es erneut",
| "Ihr Konto") breaks that. "Sie" at the start of a sentence as the pronoun for a feminine noun or a plural
| ("Sie gilt, sobald du den Link öffnest") is correct and not touched: only a verb followed by "Sie" and the
| possessives "Ihr…" are formal address.
*/

it('addresses the reader with du in every German text', function () {
    $texts = json_decode((string) file_get_contents(__DIR__.'/../../../lang/de.json'), true, 512, JSON_THROW_ON_ERROR);
    $formal = [];

    foreach ($texts as $key => $text) {
        if (preg_match('/\b\p{L}+(en|t) Sie\b|\b(Ihr|Ihre|Ihrem|Ihren|Ihrer|Ihres|Ihnen)\b/u', (string) $text) === 1) {
            $formal[] = $key;
        }
    }

    expect($formal)->toBe([]);
});

it('finds the formal form the test is written against', function () {
    foreach (['Versuchen Sie es erneut.', 'Prüfen Sie den Dienst.', 'in Ihrem Netz', 'Wir helfen Ihnen'] as $text) {
        expect(preg_match('/\b\p{L}+(en|t) Sie\b|\b(Ihr|Ihre|Ihrem|Ihren|Ihrer|Ihres|Ihnen)\b/u', $text))->toBe(1);
    }
    foreach (['Sie gilt, sobald du den Link öffnest.', 'Versuch es erneut.'] as $text) {
        expect(preg_match('/\b\p{L}+(en|t) Sie\b|\b(Ihr|Ihre|Ihrem|Ihren|Ihrer|Ihres|Ihnen)\b/u', $text))->toBe(0);
    }
});
