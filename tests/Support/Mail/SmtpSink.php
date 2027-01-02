<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Mail;

use RuntimeException;

/** Starts smtp-sink.php in its own process and tells its port and what it received. */
final class SmtpSink
{
    /** @var resource */
    private $process;

    public readonly int $port;

    private readonly string $out;

    public function __construct(string $mode = 'ok')
    {
        $dir = sys_get_temp_dir().'/tesserarr-smtp-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $portFile = $dir.'/port';
        $this->out = $dir.'/message';
        $process = proc_open([PHP_BINARY, __DIR__.'/smtp-sink.php', $portFile, $mode, $this->out], [], $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('The SMTP sink did not start.');
        }
        $this->process = $process;
        // Generous for a loaded CI runner; a sink that is up ends the wait at once.
        for ($i = 0; $i < 500 && ! is_file($portFile); $i++) {
            usleep(20_000);
        }
        $port = is_file($portFile) ? (int) file_get_contents($portFile) : 0;
        if ($port < 1) {
            $this->stop();
            throw new RuntimeException('The SMTP sink reported no port within 10 seconds.');
        }
        $this->port = $port;
    }

    /** The DATA of the message, once the client sent it. */
    public function received(): ?string
    {
        for ($i = 0; $i < 100 && ! is_file($this->out); $i++) {
            usleep(20_000);
        }

        return is_file($this->out) ? (string) file_get_contents($this->out) : null;
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
