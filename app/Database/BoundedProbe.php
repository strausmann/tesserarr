<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database;

use Closure;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Runs a question to the database server with an end. libpq offers none for a
 * server that accepts the connection and then stops answering
 * (`connect_timeout` covers only the connecting), so the question is asked in a
 * child process that is killed when the time is up, as
 * App\Broadcasting\LiveDatabase does for the WebSocket server.
 */
final class BoundedProbe
{
    /** What the message of an unanswered probe contains (DatabaseFailure). */
    public const SILENT = 'the server did not answer in time';

    /**
     * @param  Closure(): void  $probe  has to use a connection of its own
     *
     * @throws PDOException the driver's failure, or SILENT when the time is up
     * @throws RuntimeException for every other failure, naming its class only
     */
    public static function run(Closure $probe, float $seconds): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('No pipe to a process for the database probe.');
        }
        [$ours, $theirs] = $pair;
        $child = pcntl_fork();
        if ($child === -1) {
            throw new RuntimeException('No process for the database probe.');
        }
        if ($child === 0) {
            // Ends by SIGKILL in every case: no destructor may run here, it
            // would write to the connections shared with the parent.
            try {
                fclose($ours);
                self::answer($theirs, $probe);
            } finally {
                posix_kill(posix_getpid(), SIGKILL);
            }
        }
        fclose($theirs);

        try {
            $answer = json_decode(self::receive($ours, $seconds), true);
        } finally {
            fclose($ours);
            posix_kill($child, SIGKILL);
            pcntl_waitpid($child, $status);
        }
        if (! is_array($answer)) {
            throw new RuntimeException('The database probe ended without an answer.');
        }
        if (isset($answer['driver'])) {
            throw new PDOException((string) $answer['driver']);
        }
        if (isset($answer['failed'])) {
            throw new RuntimeException('The database probe failed: '.$answer['failed']);
        }
    }

    /** In the child. The message of the driver goes to the parent only, never to an output. */
    private static function answer(mixed $pipe, Closure $probe): void
    {
        try {
            $probe();
            $answer = ['ok' => true];
        } catch (PDOException $e) {
            $answer = ['driver' => $e->getMessage()];
        } catch (Throwable $e) {
            $answer = ['failed' => $e::class];
        }

        $bytes = (string) json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE);
        while ($bytes !== '' && ($written = fwrite($pipe, $bytes)) !== false && $written > 0) {
            $bytes = substr($bytes, $written);
        }
    }

    /** @param resource $pipe */
    private static function receive($pipe, float $seconds): string
    {
        $deadline = microtime(true) + $seconds;
        $bytes = '';
        stream_set_blocking($pipe, false);
        while (! feof($pipe)) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new PDOException(self::SILENT);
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
