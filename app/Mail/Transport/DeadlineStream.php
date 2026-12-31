<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail\Transport;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;

/**
 * The socket of one SMTP delivery, with one deadline for all of it: connect,
 * TLS, every command and answer, and the message. The stream of the mailer has
 * a timeout per read only, so a server that answers byte by byte keeps it for
 * ever, past `max_execution_time` in a web request too: PHP stays inside one
 * read. Here the socket does not block, and every wait ends at the deadline
 * (or after `$idle` seconds without a byte).
 *
 * The answers are bounded too: the mailer collects every continuation line,
 * so a server without an end would fill the memory of the process.
 *
 * The clock starts at connect. The name lookup of the host is not covered.
 * Stands in for Symfony's SocketStream, which is final, with the methods
 * EsmtpTransport calls on it.
 */
final class DeadlineStream extends AbstractStream
{
    /** Bytes of one answer line, CRLF included. RFC 5321 (4.5.3.1.5) allows 512. */
    public const LINE_LIMIT = 4096;

    /** Bytes of all answers of one delivery. A delivery to one recipient reads a few kilobytes, a long EHLO answer included. */
    public const ANSWER_LIMIT = 65536;

    private string $host = 'localhost';

    private int $port = 25;

    private bool $tls = true;

    /** @var array<string, mixed> */
    private array $options = [];

    private float $deadline = 0.0;

    private bool $expired = false;

    /** Bytes of answers read since this delivery started. */
    private int $read = 0;

    private bool $tooLarge = false;

    /** Set by allow(): a reconnect within that delivery keeps its deadline. */
    private bool $allowed = false;

    public function __construct(private float $budget, private readonly float $idle) {}

    /** A new delivery, maybe over the connection the last one left open: $budget seconds from now. */
    public function allow(float $budget): void
    {
        $this->budget = $budget;
        $this->deadline = microtime(true) + $budget;
        $this->expired = false;
        $this->allowed = true;
        $this->read = 0;
        $this->tooLarge = false;
    }

    public function setHost(string $host): static
    {
        $this->host = $host;

        return $this;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function setPort(int $port): static
    {
        $this->port = $port;

        return $this;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    /** No TLS from the start; STARTTLS is still possible. */
    public function disableTls(): static
    {
        $this->tls = false;

        return $this;
    }

    public function isTLS(): bool
    {
        return $this->tls;
    }

    /** @param array<string, mixed> $options of the stream context */
    public function setStreamOptions(array $options): static
    {
        $this->options = $options;

        return $this;
    }

    /** Whether a wait was given up because the server took too long. */
    public function expired(): bool
    {
        return $this->expired;
    }

    /** Whether the server answered with more than a mail server has to say. */
    public function tooLarge(): bool
    {
        return $this->tooLarge;
    }

    public function initialize(): void
    {
        // The mailer reconnects inside one delivery when a kept connection no longer answers.
        if (! $this->allowed) {
            $this->deadline = microtime(true) + $this->budget;
            $this->read = 0;
            $this->tooLarge = false;
        }
        $this->expired = false;

        $options = $this->options;
        // TLS 1.2 or 1.3 only.
        $options['ssl']['crypto_method'] ??= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

        $stream = @stream_socket_client(
            'tcp://'.$this->host.':'.$this->port,
            $errno,
            $error,
            $this->wait(),
            STREAM_CLIENT_CONNECT,
            stream_context_create($options),
        );
        if ($stream === false) {
            $this->expired = microtime(true) >= $this->deadline;

            throw new TransportException(sprintf('Connection could not be established with host "%s": %s', $this->getReadConnectionDescription(), $error));
        }
        stream_set_blocking($stream, false);
        $this->stream = $stream;
        $this->in = &$this->stream;
        $this->out = &$this->stream;

        if ($this->tls) {
            $this->startTLS();
        }
    }

    public function startTLS(): bool
    {
        error_clear_last();
        // 0 while the handshake waits for the server.
        while (($done = @stream_socket_enable_crypto($this->socket(), true)) === 0) {
            $this->await(false);
        }
        if ($done !== true) {
            throw new TransportException('Unable to connect with '.($this->tls ? 'TLS' : 'STARTTLS').': '.(error_get_last()['message'] ?? 'the handshake failed'));
        }

        return true;
    }

    public function write(string $bytes, bool $debug = true): void
    {
        $length = strlen($bytes);
        for ($written = 0; $written < $length;) {
            $this->assertInTime();
            $now = @fwrite($this->socket(), substr($bytes, $written));
            if ($now === false) {
                throw new TransportException('Unable to write bytes on the wire.');
            }
            if ($now === 0) {
                $this->await(true);
            }
            $written += $now;
        }
    }

    public function readLine(): string
    {
        $line = '';
        while (true) {
            $this->assertInTime();
            $this->assertNotTooLarge();
            // With a length: without one fgets itself buffers until the line ends.
            $part = @fgets($this->socket(), max(2, self::LINE_LIMIT + 2 - strlen($line)));
            if (is_string($part) && $part !== '') {
                $line .= $part;
                $this->read += strlen($part);
                $this->tooLarge = strlen($line) > self::LINE_LIMIT || $this->read > self::ANSWER_LIMIT;
                $this->assertNotTooLarge();
                if (str_ends_with($line, "\n")) {
                    return $line;
                }

                continue;
            }
            if (feof($this->socket())) {
                if ($line !== '') {
                    return $line;
                }

                throw new TransportException(sprintf('Connection to "%s" has been closed unexpectedly.', $this->getReadConnectionDescription()));
            }
            $this->await(false);
        }
    }

    public function terminate(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }

        parent::terminate();
    }

    protected function getReadConnectionDescription(): string
    {
        return $this->host.':'.$this->port;
    }

    /** @return resource */
    private function socket()
    {
        if (! is_resource($this->stream)) {
            throw new TransportException('The connection to the mail server is closed.');
        }

        return $this->stream;
    }

    /** Waits until the socket can be read or written; gives up after `$idle` seconds or at the deadline. */
    private function await(bool $write): void
    {
        $this->assertInTime();
        $seconds = $this->wait();
        $read = $write ? [] : [$this->socket()];
        $writable = $write ? [$this->socket()] : [];
        $except = [];
        $ready = @stream_select($read, $writable, $except, (int) $seconds, (int) (fmod($seconds, 1) * 1_000_000));
        // false: a signal interrupted the wait; the caller tries again.
        if ($ready === 0) {
            $this->expired = true;

            throw new TransportException(sprintf('Connection to "%s" timed out.', $this->getReadConnectionDescription()));
        }
        // Ready and still nothing to do (a TLS record that is not complete): do not spin.
        usleep(1000);
    }

    private function wait(): float
    {
        return max(0.001, min($this->idle, $this->deadline - microtime(true)));
    }

    private function assertNotTooLarge(): void
    {
        if ($this->tooLarge) {
            throw new TransportException(sprintf('Connection to "%s" answered with too much.', $this->getReadConnectionDescription()));
        }
    }

    private function assertInTime(): void
    {
        if (microtime(true) >= $this->deadline) {
            $this->expired = true;

            throw new TransportException(sprintf('Connection to "%s" timed out.', $this->getReadConnectionDescription()));
        }
    }
}
