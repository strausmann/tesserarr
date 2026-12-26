<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Closure;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

/**
 * How the WebSocket server reads the database (ADR-0025). One event loop
 * serves every socket, so a read must have an end. libpq has none to offer for
 * a server that stops answering: `connect_timeout` covers only the connecting,
 * the server's statement and lock timeouts need a server that still works, and
 * the kernel keeps acknowledging for a hung one. So `reverb:start` reads in a
 * child process of its own, on a connection of its own, and kills it after
 * LIMIT_SECONDS. Everywhere else (the tests of the checks) the read runs in
 * this process.
 */
final class LiveDatabase
{
    /** The longest the event loop waits for one read. */
    public const LIMIT_SECONDS = 3;

    /** After a read that hung, how long new subscriptions are refused without asking again. */
    public const SILENT_SECONDS = 10;

    private const CONNECTION = 'live';

    /** The server gives up first, so an abandoned query does not stay waiting for a lock. */
    private const SERVER_MILLISECONDS = 2000;

    private float $silentUntil = 0.0;

    public function __construct(private readonly bool $apart = false) {}

    /**
     * What $read answers; it must be made of arrays and scalars. A read that fails or takes too long throws.
     * $insist asks even right after a read that hung (the periodic check of the sockets).
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function read(Closure $read, bool $insist = false): mixed
    {
        if (! $this->apart) {
            return $read();
        }
        if (! $insist && microtime(true) < $this->silentUntil) {
            throw new RuntimeException('The database did not answer a moment ago.');
        }

        $started = microtime(true);
        try {
            return $this->inChild($read);
        } catch (RuntimeException $e) {
            if (microtime(true) - $started >= 1) {
                $this->silentUntil = microtime(true) + self::SILENT_SECONDS;
            }

            throw $e;
        }
    }

    private function inChild(Closure $read): mixed
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('No pipe to a process for the database read.');
        }
        [$ours, $theirs] = $pair;
        $child = pcntl_fork();
        if ($child === -1) {
            throw new RuntimeException('No process for the database read.');
        }
        if ($child === 0) {
            // Ends by SIGKILL in every case: no destructor and no shutdown function of the server may run here, they
            // would write to the sockets and connections this process shares with its parent.
            try {
                fclose($ours);
                $this->answer($theirs, $read);
            } finally {
                posix_kill(posix_getpid(), SIGKILL);
            }
        }
        fclose($theirs);

        try {
            $answer = unserialize($this->receive($ours), ['allowed_classes' => false]);
        } finally {
            fclose($ours);
            posix_kill($child, SIGKILL);
            pcntl_waitpid($child, $status);
        }
        if (! is_array($answer) || ! array_key_exists('value', $answer)) {
            throw new RuntimeException('The database read failed: '.(is_array($answer) ? (string) ($answer['failed'] ?? 'unknown') : 'no answer'));
        }

        return $answer['value'];
    }

    /** In the child: a connection of its own, never the one the parent may hold, then the read. */
    private function answer(mixed $pipe, Closure $read): void
    {
        try {
            $default = (string) config('database.default');
            // This process ends after the read: nothing else sees the changed configuration.
            config([ // @phpstan-ignore disallowed.function (a process of its own)
                'database.connections.'.self::CONNECTION => [...(array) config("database.connections.{$default}"), 'options' => [PDO::ATTR_TIMEOUT => 2] + (array) config("database.connections.{$default}.options", [])],
                'database.default' => self::CONNECTION,
            ]);
            // A cache in the database (the restart signal) must take the new connection as well.
            app('cache')->forgetDriver((string) config('cache.default'));
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::unprepared('set statement_timeout = '.self::SERVER_MILLISECONDS.'; set lock_timeout = '.self::SERVER_MILLISECONDS);
            }
            $answer = ['value' => $read()];
        } catch (Throwable $e) {
            // The class alone: the message of a query carries values.
            $answer = ['failed' => $e::class];
        }

        $bytes = serialize($answer);
        while ($bytes !== '' && ($written = fwrite($pipe, $bytes)) !== false && $written > 0) {
            $bytes = substr($bytes, $written);
        }
    }

    /** @param resource $pipe */
    private function receive($pipe): string
    {
        $deadline = microtime(true) + self::LIMIT_SECONDS;
        $bytes = '';
        stream_set_blocking($pipe, false);
        while (! feof($pipe)) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new RuntimeException('The database did not answer in time.');
            }
            $read = [$pipe];
            $write = $except = null;
            // Silenced: a signal that interrupts the wait is not an error, the loop waits on.
            if (@stream_select($read, $write, $except, (int) $left, (int) (fmod($left, 1) * 1_000_000)) > 0) {
                $bytes .= (string) fread($pipe, 65536);
            }
        }

        return $bytes;
    }
}
