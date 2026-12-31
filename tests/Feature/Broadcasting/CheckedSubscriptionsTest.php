<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Broadcasting\ChannelAccess;
use App\Broadcasting\CheckedSubscriptions;
use App\Broadcasting\SocketSweep;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Reverb\Application;
use Laravel\Reverb\Contracts\ApplicationProvider;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Contracts\WebSocketConnection;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelConnectionManager;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\EventHandler;
use Laravel\Reverb\Protocols\Pusher\Managers\ArrayChannelConnectionManager;
use Laravel\Reverb\Protocols\Pusher\Managers\ArrayChannelManager;
use Ratchet\RFC6455\Messaging\Frame;

/*
| What the WebSocket server subscribes (ADR-0025), asked in this process: the
| answers a real server gives over a socket are in
| tests/Concurrency/LiveRevocationTest.php.
*/

/** A connection that keeps what it is told. */
function fakeConnection(string $id = '1.1'): Connection
{
    $socket = new class implements WebSocketConnection
    {
        public function id(): int|string
        {
            return 1;
        }

        public function send(mixed $message): void {}

        public function close(mixed $message = null): void {}
    };

    /** @var Application $application */
    $application = app(ApplicationProvider::class)->findByKey((string) config('reverb.apps.apps.0.key'));

    return new class($socket, $application, null, $id) extends Connection
    {
        /** @var list<string> */
        public array $events = [];

        public bool $closed = false;

        public function __construct(WebSocketConnection $socket, Application $application, ?string $origin, private readonly string $socketId)
        {
            parent::__construct($socket, $application, $origin);
        }

        public function identifier(): string
        {
            return $this->socketId;
        }

        public function id(): string
        {
            return $this->socketId;
        }

        public function send(string $message): void
        {
            $this->events[] = (string) json_decode($message, true)['event'];
        }

        public function control(string $type = Frame::OP_PING): void {}

        public function terminate(): void
        {
            $this->closed = true;
        }
    };
}

/** Subscribes with what /broadcasting/auth would sign for the account; answers the event sent back. */
function subscribeAs(Connection $connection, string $channel, ?string $userId, ?string $data = null, ?string $auth = null): string
{
    $data ??= $userId === null ? null : (string) json_encode(['user_id' => $userId, 'epoch' => (int) User::query()->whereKey($userId)->value('sign_in_epoch')]);
    $signed = $connection->id().':'.$channel.':'.$data;
    $auth ??= 'key:'.hash_hmac('sha256', $signed, $connection->app()->secret());

    app(EventHandler::class)->subscribe($connection, $channel, $auth, $data);

    return $connection->events[array_key_last($connection->events)];
}

beforeEach(function () {
    config(['reverb.apps.apps.0.secret' => 'test-secret', 'reverb.apps.apps.0.key' => 'key', 'reverb.apps.apps.0.app_id' => 'app']);
    // What `reverb:start` binds for the server process; this process has no server.
    app()->singleton(ChannelManager::class, ArrayChannelManager::class);
    app()->bind(ChannelConnectionManager::class, ArrayChannelConnectionManager::class);
});

it('is the event handler of the server', function () {
    expect(app(EventHandler::class))->toBeInstanceOf(CheckedSubscriptions::class);
});

it('subscribes an account to a channel it may have', function (string $channel) {
    $user = User::factory()->operator()->create();

    expect(subscribeAs(fakeConnection(), str_replace('{id}', (string) $user->id, $channel), (string) $user->id))
        ->toBe('pusher_internal:subscription_succeeded');
})->with(['private-status', 'private-satellites', 'private-App.Models.User.{id}']);

it('refuses what the account may not have', function (string $channel, string $role) {
    $user = User::factory()->withRole($role)->create();

    expect(subscribeAs(fakeConnection(), $channel, (string) $user->id))->toBe('pusher:subscription_error');
})->with([
    'no permission' => ['private-status', Roles::USER],
    'no permission for satellites' => ['private-satellites', Roles::USER],
    'the channel of another account' => ['private-App.Models.User.999999', Roles::OPERATOR],
    'an unknown channel' => ['private-anything', Roles::OPERATOR],
    'an encrypted variant' => ['private-encrypted-status', Roles::OPERATOR],
    'a public channel' => ['status', Roles::OPERATOR],
    'a presence channel' => ['presence-status', Roles::OPERATOR],
]);

it('refuses a locked account', function () {
    $user = User::factory()->operator()->create(['locked_at' => now()]);

    expect(subscribeAs(fakeConnection(), 'private-status', (string) $user->id))->toBe('pusher:subscription_error')
        ->and(app(ChannelAccess::class)->allows($user, 'App.Models.User.'.$user->id))->toBeFalse();
});

it('refuses a subscription that names no account that exists', function (?string $data) {
    User::factory()->operator()->create();

    expect(subscribeAs(fakeConnection(), 'private-status', null, $data))->toBe('pusher:subscription_error');
})->with([
    'no channel data' => [null],
    'no user id' => ['{}'],
    'a user id that is no number' => ['{"user_id":"alex"}'],
    'a user id that is not there' => ['{"user_id":"999999"}'],
    'not an object' => ['1'],
]);

it('refuses a signature the application did not make, before it reads the database', function () {
    $user = User::factory()->operator()->create();
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    // The channel data is given, so that the helper asks the database for nothing.
    $data = (string) json_encode(['user_id' => (string) $user->id, 'epoch' => $user->sign_in_epoch]);
    expect(subscribeAs(fakeConnection(), 'private-status', (string) $user->id, $data, 'key:'.str_repeat('0', 64)))
        ->toBe('pusher:subscription_error')
        ->and($queries)->toBe(0);
});

it('keeps a socket with the account of its first subscription', function () {
    $first = User::factory()->operator()->create();
    $second = User::factory()->operator()->create();
    $connection = fakeConnection('2.2');

    expect(subscribeAs($connection, 'private-status', (string) $first->id))->toBe('pusher_internal:subscription_succeeded')
        ->and(subscribeAs($connection, 'private-satellites', (string) $second->id))->toBe('pusher:subscription_error')
        ->and(subscribeAs($connection, 'private-satellites', (string) $first->id))->toBe('pusher_internal:subscription_succeeded');
});

it('refuses a signature made before the sessions of the account were ended', function () {
    $user = User::factory()->operator()->create();
    $before = (string) json_encode(['user_id' => (string) $user->id, 'epoch' => $user->sign_in_epoch]);
    $user->forceFill(['sign_in_epoch' => $user->sign_in_epoch + 1])->save();

    expect(subscribeAs(fakeConnection(), 'private-status', (string) $user->id, $before))->toBe('pusher:subscription_error');
});

/** Makes every query fail, as a database that does not answer; answers how to undo it. */
function breakDatabase(): Closure
{
    $default = (string) config('database.default');
    config(['database.connections.gone' => [...config("database.connections.{$default}"), 'port' => 1], 'database.default' => 'gone']);

    return fn () => config(['database.default' => $default]);
}

it('keeps the sockets of an account that may still listen, and closes the others', function () {
    $stays = User::factory()->operator()->create();
    $goes = User::factory()->operator()->create();
    $connections = [fakeConnection('3.1'), fakeConnection('3.2')];
    subscribeAs($connections[0], 'private-status', (string) $stays->id);
    subscribeAs($connections[1], 'private-status', (string) $goes->id);
    $goes->forceFill(['locked_at' => now()])->save();

    app(SocketSweep::class)->run();

    expect([$connections[0]->closed, $connections[1]->closed])->toBe([false, true]);
});

it('asks once for the accounts and once for their permissions, however many sockets are open', function () {
    foreach (User::factory()->operator()->count(3)->create() as $index => $user) {
        $connection = fakeConnection("4.{$index}");
        subscribeAs($connection, 'private-status', (string) $user->id);
        subscribeAs($connection, 'private-satellites', (string) $user->id);
    }
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    app(SocketSweep::class)->run();

    expect($queries)->toBe(2);
});

it('closes every socket once the database has not answered for too long, and not before', function () {
    $connection = fakeConnection('5.1');
    subscribeAs($connection, 'private-status', (string) User::factory()->operator()->create()->id);
    $sweep = app(SocketSweep::class);
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$warnings) {
        $warnings[] = $entry->context;
    });
    $repair = breakDatabase();

    $this->travel(SocketSweep::UNCHECKED_SECONDS - SocketSweep::EVERY_SECONDS)->seconds();
    $sweep->run();
    $early = $connection->closed;
    $this->travel(SocketSweep::EVERY_SECONDS)->seconds();
    $sweep->run();
    $repair();

    expect([$early, $connection->closed])->toBe([false, true]);
    expect($warnings)->toHaveCount(2);
});
