<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use OpenPGP\OpenPGP;
use SensitiveParameter;
use Throwable;

/**
 * Everything the OpenPGP library does with a key that was handed in: it judges
 * the key and, when the key may be used, encrypts $message to it. The library
 * can run without end or out of memory on any of these steps (judging passes a
 * key that the encryption then hangs on), so this runs only in the process of
 * KeyCheck. When a key is stored, the message is a probe: the same code as for
 * sending. Needs no framework.
 */
final class KeyWork
{
    /** @return array{facts: array<string, int|string|null>, sealed: ?string} */
    public static function run(#[SensitiveParameter] string $armored, #[SensitiveParameter] string $message): array
    {
        $facts = KeyFacts::judge($armored);
        if ($facts->reason !== null) {
            return ['facts' => $facts->toArray(), 'sealed' => null];
        }

        try {
            $keys = OpenPGP::readPublicKeys($armored);
            $sealed = OpenPGP::encrypt(OpenPGP::createLiteralMessage($message), [$keys[0]])->armor();
        } catch (Throwable) {
            return ['facts' => (new KeyFacts('unreadable', $facts->fingerprint, $facts->expiresAt))->toArray(), 'sealed' => null];
        }

        return ['facts' => $facts->toArray(), 'sealed' => $sealed];
    }
}
