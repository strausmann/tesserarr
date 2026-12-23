<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Mail;

use Strausmann\JmapClient\Exceptions\DraftNotRemoved;
use Strausmann\JmapClient\Exceptions\JmapConnectionFailed;
use Strausmann\JmapClient\Exceptions\SubmissionUnknown;
use Strausmann\JmapClient\JmapTransportException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * A transport that fails the way a JMAP delivery fails, once per entry of
 * $failures, then accepts. It records the Message-ID of each attempt.
 */
final class FlakyTransport implements TransportInterface
{
    /** @var list<string> the Message-ID header of each attempt */
    public static array $seen = [];

    /** @var list<string> kinds of failure still to come: connection, unknown, unknown_unverifiable, draft */
    public static array $failures = [];

    public static function reset(string ...$failures): void
    {
        self::$seen = [];
        self::$failures = array_values($failures);
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $text = $message->toString();
        preg_match('/^Message-ID: (<[^>\r\n]+>)/mi', $text, $id);
        self::$seen[] = $id[1] ?? '';

        $failure = array_shift(self::$failures);
        if ($failure !== null) {
            throw JmapTransportException::from(match ($failure) {
                'connection' => new JmapConnectionFailed('a method call'),
                'unknown' => new SubmissionUnknown(true, 'the submission'),
                'unknown_unverifiable' => new SubmissionUnknown(false, 'the submission'),
                'draft' => new DraftNotRemoved(false),
            });
        }

        return new SentMessage($message, $envelope ?? Envelope::create($message));
    }

    public function __toString(): string
    {
        return 'flaky://';
    }
}
