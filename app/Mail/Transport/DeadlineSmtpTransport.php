<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail\Transport;

use Closure;
use LogicException;
use ReflectionProperty;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * SMTP with one time budget per delivery: each send() sets the deadline of the
 * DeadlineStream anew, a connection kept from the last mail included, and a
 * delivery given up for time leaves as SmtpTooSlow, one given up for the size
 * of the answers as SmtpAnswerTooLarge.
 */
final class DeadlineSmtpTransport implements TransportInterface
{
    /**
     * @param  EsmtpTransport  $smtp  with a DeadlineStream
     * @param  Closure(): float  $budget  asked for every mail: a worker keeps the transport
     */
    public function __construct(public readonly EsmtpTransport $smtp, private readonly Closure $budget) {}

    /**
     * For a transport that was built with the stream of the mailer: its host, port, TLS choice, certificate options,
     * source address and timeout per read move to a DeadlineStream. Everything else stays on the transport. The
     * stream has no setter, and building the transport anew would repeat how the framework reads its settings.
     *
     * @param  Closure(): float  $budget
     */
    public static function replacing(EsmtpTransport $smtp, Closure $budget): self
    {
        $socket = $smtp->getStream();
        if (! $socket instanceof SocketStream) {
            throw new LogicException('The SMTP transport of the framework has no socket stream.');
        }

        $options = $socket->getStreamOptions();
        if ($socket->getSourceIp() !== null) {
            $options['socket']['bindto'] = $socket->getSourceIp().':0';
        }
        $stream = (new DeadlineStream($budget(), $socket->getTimeout()))
            ->setHost($socket->getHost())
            ->setPort($socket->getPort())
            ->setStreamOptions($options);
        if (! $socket->isTLS()) {
            $stream->disableTls();
        }
        (new ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($smtp, $stream);

        return new self($smtp, $budget);
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $stream = $this->stream();
        $stream->allow(($this->budget)());
        try {
            return $this->smtp->send($message, $envelope);
        } catch (TransportExceptionInterface $failed) {
            // Which command ran into the deadline does not matter, and the mailer wraps it in several ways.
            if ($stream->tooLarge()) {
                throw new SmtpAnswerTooLarge;
            }
            if ($stream->expired()) {
                throw new SmtpTooSlow;
            }

            throw $failed;
        }
    }

    public function stream(): DeadlineStream
    {
        $stream = $this->smtp->getStream();

        return $stream instanceof DeadlineStream ? $stream : throw new LogicException('The SMTP transport has no deadline stream.');
    }

    public function __toString(): string
    {
        $stream = $this->stream();

        return sprintf('smtp%s://%s:%d', $stream->isTLS() ? 's' : '', $stream->getHost(), $stream->getPort());
    }
}
