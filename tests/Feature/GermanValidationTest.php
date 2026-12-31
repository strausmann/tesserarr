<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

it('answers a failed rule in German, with a readable field name', function () {
    app()->setLocale('de');

    expect(validator(['display_name' => ''], ['display_name' => 'required'])->errors()->first())
        ->toBe('Das Feld „Anzeigename“ ist erforderlich.')
        ->and(__('validation.unique', ['attribute' => __('validation.attributes.username')]))
        ->toBe('Der Wert im Feld „Benutzername“ ist bereits vergeben.')
        ->and(validator(['method' => 'password'], ['jmap_username' => 'required_if:method,password'])->errors()->first())
        ->toBe('Das Feld „JMAP-Benutzername“ ist erforderlich, wenn Anmeldeart den Wert Passwort hat.')
        ->and(validator(['factor' => 'totp', 'passkey' => 1], ['passkey' => 'prohibited_unless:factor,passkey'])->errors()->first())
        ->toBe('Das Feld „Passkey“ ist nicht erlaubt, außer zweiter Faktor ist in Passkey.');
});
