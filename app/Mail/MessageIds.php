<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Strausmann\JmapClient\JmapClient;

/**
 * The Message-ID of a mail Tesserarr queues (RFC 5322 §3.6.4): 8 hex digits of
 * the time it was queued and 96 random bits, at the domain of the sender, in
 * lower case (a server that lower-cases ids would otherwise not find the mail
 * again). It is made once for a mail and is the same on every attempt: the
 * JMAP client asks the sending account for it before it sends (issue 202),
 * and the time says how far back that look has to reach. It names neither the
 * recipient nor anything of the content.
 */
final class MessageIds
{
    /** The domain of an id when the sender has none that is fit for one. */
    public const FALLBACK_DOMAIN = 'tesserarr.invalid';

    public static function newLocalPart(?int $now = null): string
    {
        return sprintf('%08x', $now ?? now()->getTimestamp()).bin2hex(random_bytes(12));
    }

    /** The id without angle brackets. */
    public static function make(string $localPart, ?string $senderAddress): string
    {
        $domain = strtolower(substr(strrchr((string) $senderAddress, '@') ?: '@', 1));

        return $localPart.'@'.(preg_match('/\A[a-z0-9.-]{1,253}\z/', $domain) === 1 ? $domain : self::FALLBACK_DOMAIN);
    }

    /** Unix time the mail of this message was queued, or null for an id of another kind. */
    public static function queuedAt(string $rfc5322): ?int
    {
        $id = JmapClient::messageIdOf($rfc5322);
        if ($id === null || preg_match('/\A([0-9a-f]{8})[0-9a-f]{24}@/', $id, $found) !== 1) {
            return null;
        }
        $time = (int) hexdec($found[1]);

        // An id from the future is not one of ours.
        return $time <= now()->getTimestamp() + JmapClient::SCAN_TOLERANCE ? $time : null;
    }
}
