<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// For SmtpDeadlineTest: reads one answer line from a source that never pauses and never ends the line, with 8 MiB of
// memory to spare. A source of its own instead of a server: what a socket has at hand depends on the load of the
// machine, this always has more. Prints "too-large" when the stream gives the line up.

use App\Mail\Transport\DeadlineStream;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;

require __DIR__.'/../../../vendor/autoload.php';

stream_wrapper_register('endless', get_class(new class
{
    /** @var resource|null */
    public $context;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_read(int $length): string
    {
        return str_repeat('a', $length);
    }

    public function stream_eof(): bool
    {
        return false;
    }
}));

$stream = new DeadlineStream(30, 5);
$stream->allow(30);
(new ReflectionProperty(AbstractStream::class, 'stream'))->setValue($stream, fopen('endless://answer', 'r'));
ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 * 1024));

try {
    $stream->readLine();
} catch (TransportException) {
    echo $stream->tooLarge() ? 'too-large' : 'given-up';
}
