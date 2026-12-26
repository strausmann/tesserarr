<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Laravel\Reverb\Servers\Reverb\Console\Commands\StartServer;
use React\EventLoop\Loop;

/**
 * `reverb:start` with the server's check of its open sockets (SocketSweep) on
 * the same event loop. A command of its own class, not a listener to
 * CommandStarting: the console does not dispatch that in the testing
 * environment, so a listener would not be tested.
 */
final class StartLiveServer extends StartServer
{
    public function handle(): void
    {
        SocketSweep::schedule(Loop::get());

        parent::handle();
    }
}
