<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Reverb\Contracts\ApplicationProvider;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use PDO;
use React\EventLoop\LoopInterface;
use Throwable;

/**
 * The WebSocket server's own check of its open sockets (ADR-0025): every
 * EVERY_SECONDS it asks the database once about all connected accounts and
 * closes each socket whose account is gone, locked, has a newer sign-in epoch
 * or may no longer have one of its channels. The closing call of a change
 * (LiveConnections) is faster; this is what makes the end of access not depend
 * on that one call, nor on any worker.
 *
 * A database that does not answer disconnects nobody at once: a restart or an
 * update of PostgreSQL takes well under UNCHECKED_SECONDS. Once the last
 * answered check is older than that, every socket is closed: a server that
 * cannot ask who may listen lets nobody listen.
 */
final class SocketSweep
{
    public const EVERY_SECONDS = 30;

    public const UNCHECKED_SECONDS = 120;

    private CarbonImmutable $answered;

    public function __construct(
        private readonly ApplicationProvider $applications,
        private readonly ChannelAccess $access,
        private readonly int $unchecked = self::UNCHECKED_SECONDS,
    ) {
        $this->answered = CarbonImmutable::now();
    }

    /** Puts the check on the event loop of `reverb:start`. */
    public static function schedule(LoopInterface $loop): void
    {
        // A database that is gone must not hold the event loop for the 30 seconds PDO waits for a connection.
        foreach (['pgsql', DB::getDefaultConnection()] as $name) {
            // The process of reverb:start alone, set once while it starts: no request shares it.
            config(["database.connections.{$name}.options" => [PDO::ATTR_TIMEOUT => 2] + (array) config("database.connections.{$name}.options", [])]); // @phpstan-ignore disallowed.function (a server process of its own)
        }
        $testing = app()->environment('testing');
        $every = $testing ? (int) Env::get('TESSERARR_TEST_LIVE_SWEEP', self::EVERY_SECONDS) : self::EVERY_SECONDS;
        $sweep = app()->make(self::class);

        $loop->addPeriodicTimer($every, static function () use ($sweep): void {
            $sweep->run();
        });
    }

    public function run(): void
    {
        $sockets = $this->sockets();
        if ($sockets === []) {
            $this->answered = CarbonImmutable::now();

            return;
        }

        try {
            $refused = $this->refused($sockets);
            $this->answered = CarbonImmutable::now();
        } catch (Throwable $e) {
            Log::warning('The open sockets could not be checked against the database.', ['exception' => $e::class]);
            $refused = $this->answered->diffInSeconds(CarbonImmutable::now()) >= $this->unchecked ? $sockets : [];
            // The next check connects anew: a connection that died unnoticed would make it wait, not fail.
            DB::disconnect();
        }

        foreach ($refused as $socket) {
            $socket['connection']->disconnect();
        }
    }

    /** @return array<string, array{connection: Connection, account: int, epoch: int, channels: list<string>}> */
    private function sockets(): array
    {
        $sockets = [];
        foreach ($this->applications->all() as $application) {
            foreach (app(ChannelManager::class)->for($application)->all() as $channel) {
                foreach ($channel->connections() as $id => $connection) {
                    $sockets[$id] ??= [
                        'connection' => $connection->connection(),
                        'account' => (int) $connection->data('user_id'),
                        'epoch' => (int) $connection->data('epoch'),
                        'channels' => [],
                    ];
                    $sockets[$id]['channels'][] = substr($channel->name(), strlen('private-'));
                }
            }
        }

        return $sockets;
    }

    /**
     * @param  array<string, array{connection: Connection, account: int, epoch: int, channels: list<string>}>  $sockets
     * @return array<string, array{connection: Connection, account: int, epoch: int, channels: list<string>}>
     */
    private function refused(array $sockets): array
    {
        $users = User::query()->findMany(array_values(array_unique(array_column($sockets, 'account'))));
        $allowed = $this->access->among($users);

        return array_filter($sockets, function (array $socket) use ($users, $allowed): bool {
            $user = $users->find($socket['account']);
            if (! $user instanceof User || $user->sign_in_epoch !== $socket['epoch']) {
                return true;
            }

            return array_any($socket['channels'], fn (string $channel) => ! $allowed($user, $channel));
        });
    }
}
