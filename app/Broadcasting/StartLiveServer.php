<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Support\Facades\Cache;
use Laravel\Reverb\Servers\Reverb\Console\Commands\StartServer;
use Laravel\Reverb\Servers\Reverb\Http\Server;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use Throwable;

/**
 * `reverb:start` with the server's check of its open sockets (SocketSweep) on
 * the same event loop, and with every read of the database bounded
 * (LiveDatabase). A command of its own class, not a listener to
 * CommandStarting: the console does not dispatch that in the testing
 * environment, so a listener would not be tested.
 */
final class StartLiveServer extends StartServer
{
    public function handle(): void
    {
        app()->instance(LiveDatabase::class, new LiveDatabase(apart: true));
        SocketSweep::schedule(Loop::get());

        parent::handle();
    }

    /**
     * As in Reverb, with one difference: a signal that cannot be read is not a
     * reason to stop. Reverb reads it from the cache every five seconds; with
     * the cache in the database the failure ended the event loop, so the server
     * left with exit code 0 and without a message a few seconds after the
     * database went away.
     */
    protected function ensureRestartCommandIsRespected(Server $server, LoopInterface $loop, string $host, string $port): void
    {
        $database = app(LiveDatabase::class);
        /** @var array{0: mixed}|null $known the signal as first read */
        $known = null;
        $check = function () use ($database, $server, $host, $port, &$known): void {
            try {
                $signal = $database->read(static fn (): array => [Cache::get('laravel:reverb:restart')]);
            } catch (Throwable) {
                return;
            }
            $known ??= $signal;
            if ($signal === $known) {
                return;
            }

            $this->gracefullyDisconnect();

            $server->stop();

            $this->components->info("Stopping server on {$host}:{$port}");
        };

        $check();
        $loop->addPeriodicTimer(5, $check);
    }
}
