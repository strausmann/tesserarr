<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient;

use Closure;
use Strausmann\JmapClient\Exceptions\JmapException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * A Symfony mailer transport over JMAP: Laravel's mailer (Mail::extend('jmap'))
 * renders the message, this transport hands its MIME text to JmapClient. The
 * client is made for each message (the closure), so a long-running worker
 * never keeps credentials or a session of an earlier message.
 *
 * A failure of the client becomes a TransportException with the client's
 * classified message: never the text the JMAP server sent.
 */
final class JmapTransport extends AbstractTransport
{
    /** @param Closure(): JmapClient $client */
    public function __construct(
        private readonly Closure $client,
        private readonly string $name = 'jmap',
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        try {
            $submission = ($this->client)()->sendMessage($message->toString(), $message->getEnvelope());
        } catch (JmapException $failed) {
            throw new TransportException($failed->getMessage(), $failed->getCode());
        }

        $message->setMessageId($submission);
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
