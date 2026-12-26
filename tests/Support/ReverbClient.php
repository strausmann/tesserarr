<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * The smallest WebSocket client the tests need to talk to a real Reverb: it
 * subscribes by hand, so a test can hold a signature back and use it later,
 * as a client that wants to keep listening would.
 */
final class ReverbClient
{
    /** @var resource */
    private $socket;

    private string $buffer = '';

    public string $socketId = '';

    public function __construct(int $port, string $key)
    {
        $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 5);
        if ($socket === false) {
            throw new RuntimeException("cannot reach Reverb: {$message}");
        }
        $this->socket = $socket;
        stream_set_timeout($this->socket, 0, 50_000);
        fwrite($this->socket, "GET /app/{$key}?protocol=7 HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nOrigin: http://localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: ".base64_encode(random_bytes(16))."\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $deadline = microtime(true) + 5;
        while (! str_contains($this->buffer, "\r\n\r\n")) {
            $this->fill($deadline);
        }
        $this->buffer = substr($this->buffer, (int) strpos($this->buffer, "\r\n\r\n") + 4);
        $hello = $this->expect('pusher:connection_established');
        $this->socketId = (string) json_decode((string) $hello['data'], true)['socket_id'];
    }

    /** @param array<string, mixed> $data */
    public function send(string $event, array $data, ?string $channel = null): void
    {
        $payload = (string) json_encode(array_filter(['event' => $event, 'channel' => $channel, 'data' => $data], fn (mixed $value) => $value !== null));
        $length = strlen($payload);
        $mask = random_bytes(4);
        $header = "\x81".($length < 126 ? chr(0x80 | $length) : chr(0x80 | 126).pack('n', $length));
        fwrite($this->socket, $header.$mask.($payload ^ str_pad('', $length, $mask)));
    }

    /**
     * The next message, or null when none arrives in time or the server closed the socket.
     *
     * @return array<string, mixed>|null
     */
    public function read(float $seconds = 2.0): ?array
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if (strlen($this->buffer) >= 2) {
                $opcode = ord($this->buffer[0]) & 0x0F;
                $length = ord($this->buffer[1]) & 0x7F;
                $start = 2;
                if ($length === 126 && strlen($this->buffer) >= 4) {
                    $length = unpack('n', substr($this->buffer, 2, 2))[1];
                    $start = 4;
                }
                if (strlen($this->buffer) >= $start + $length) {
                    $payload = substr($this->buffer, $start, $length);
                    $this->buffer = substr($this->buffer, $start + $length);
                    if ($opcode === 8) {
                        return null;
                    }
                    if ($opcode === 1) {
                        return (array) json_decode($payload, true);
                    }

                    continue;
                }
            }
            $chunk = fread($this->socket, 8192);
            if ($chunk !== false && $chunk !== '') {
                $this->buffer .= $chunk;
            } elseif (feof($this->socket)) {
                return null;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function expect(string $event): array
    {
        $message = $this->read(5);
        if (($message['event'] ?? null) !== $event) {
            throw new RuntimeException("expected {$event}, got ".json_encode($message));
        }

        return $message;
    }

    private function fill(float $deadline): void
    {
        $chunk = fread($this->socket, 8192);
        if ($chunk !== false && $chunk !== '') {
            $this->buffer .= $chunk;
        } elseif (microtime(true) > $deadline) {
            throw new RuntimeException('no handshake from Reverb');
        }
    }

    public function __destruct()
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
    }
}
