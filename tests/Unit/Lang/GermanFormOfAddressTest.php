<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| The German interface addresses the reader as "du". A text in the formal form ("Versuchen Sie es erneut",
| "Sind Sie sicher?", "Ihr Konto") breaks that.
|
| The formal "Sie" is written with a capital letter in the middle of a sentence, and that is what the pattern looks
| for: a capital "Sie" that follows a word or a comma (whatever the verb ends in: "Sind Sie", "Tun Sie", "wenn Sie",
| "Versuchen Sie"), and the possessives "Ihr…". A "Sie" at the start of a sentence, after a full stop or at the start of
| the text, is the pronoun for a feminine noun or a plural ("Sie gilt, sobald du den Link öffnest") and not touched: a
| capital letter there says nothing, and such a text is read, not matched.
*/

/** The formal form of address in a German text: one pattern for the check and for its self-test. */
const GERMAN_FORMAL_ADDRESS = '/(?<=[\p{L},;]) Sie\b|\b(Ihr|Ihre|Ihrem|Ihren|Ihrer|Ihres|Ihnen)\b/u';

it('addresses the reader with du in every German text', function () {
    $texts = json_decode((string) file_get_contents(__DIR__.'/../../../lang/de.json'), true, 512, JSON_THROW_ON_ERROR);
    $formal = [];

    foreach ($texts as $key => $text) {
        if (preg_match(GERMAN_FORMAL_ADDRESS, (string) $text) === 1) {
            $formal[] = $key;
        }
    }

    expect($formal)->toBe([]);
});

it('finds the formal form the test is written against', function () {
    $formal = [
        'Versuchen Sie es erneut.',
        'Prüfen Sie den Dienst.',
        'Sind Sie sicher?',
        'Tun Sie das nicht.',
        'Wenn Sie den Link öffnen, geht es weiter.',
        'Dann können Sie es versuchen.',
        'Es klappt nicht, Sie müssen warten.',
        'in Ihrem Netz',
        'Ihre Rolle',
        'Wir helfen Ihnen',
    ];
    foreach ($formal as $text) {
        expect(preg_match(GERMAN_FORMAL_ADDRESS, $text))->toBe(1, $text);
    }

    $du = [
        'Sie gilt, sobald du den Link öffnest.',
        'Das Konto ist neu. Sie bekommt einen Link.',
        'Versuch es erneut.',
        'Bist du sicher?',
        'Wenn du den Link öffnest, geht es weiter.',
    ];
    foreach ($du as $text) {
        expect(preg_match(GERMAN_FORMAL_ADDRESS, $text))->toBe(0, $text);
    }
});
