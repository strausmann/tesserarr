<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
| Every mail leaves through OutgoingMail, where `mail.without_key` is applied
| (ADR-0030). This reads source text, not behaviour: there is no way to
| observe "no other code sends mail". It cannot tell a comment from a call,
| and it does not see a mailer resolved from the container under another name.
*/

it('sends mail through OutgoingMail only', function () {
    $allowed = ['Mail/OutgoingMail.php', 'Mail/MailSetup.php'];
    $found = [];
    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        if (in_array($file->getRelativePathname(), $allowed, true)) {
            continue;
        }
        foreach (explode("\n", $file->getContents()) as $number => $line) {
            if (preg_match('/\bMail::(to|mailer|send|raw|queue|later|html|plain)\(|MailManager::class|->mailer\(/', $line) === 1) {
                $found[] = "app/{$file->getRelativePathname()}:".($number + 1);
            }
        }
    }

    expect($found)->toBe([]);
});
