<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Broadcasting\LiveDatabase;
use App\Broadcasting\SocketSweep;
use App\Broadcasting\StartLiveServer;
use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\Managers\ArrayChannelManager;
use Laravel\Reverb\Servers\Reverb\Http\Server;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/*
| The reads of the WebSocket server (ADR-0025): each one ends, whatever the
| database does. The reads in the tests never touch a database, so the child
| process shares nothing with the transaction of the test.
*/

/** Runs the read and answers [what it returned or threw, how long it took]. */
function timed(LiveDatabase $database, Closure $read, bool $insist = false): array
{
    $started = microtime(true);
    try {
        $answer = $database->read($read, $insist);
    } catch (RuntimeException $e) {
        $answer = $e->getMessage();
    }

    return [$answer, microtime(true) - $started];
}

it('reads in a process of its own and hands the answer back, however large', function () {
    [$answer] = timed(new LiveDatabase(apart: true), fn () => ['pid' => getmypid(), 'ids' => range(1, 100_000)]);

    expect($answer['pid'])->not->toBe(getmypid())
        ->and(count($answer['ids']))->toBe(100_000);
});

it('gives up a read that hangs, then refuses at once, and asks again when insisted', function () {
    $database = new LiveDatabase(apart: true);
    $hangs = function (): array {
        sleep(20);

        return [];
    };

    [$first, $firstTook] = timed($database, $hangs);
    [$second, $secondTook] = timed($database, fn () => ['asked']);
    [$third] = timed($database, fn () => ['asked'], insist: true);

    expect([$first, $second, $third])->toBe(['The database did not answer in time.', 'The database did not answer a moment ago.', ['asked']])
        ->and($firstTook)->toBeGreaterThanOrEqual((float) LiveDatabase::LIMIT_SECONDS)->toBeLessThan(LiveDatabase::LIMIT_SECONDS + 1.0)
        ->and($secondTook)->toBeLessThan(0.1);
});

/*
| What runs in the child process and in the server process, run here: neither is
| counted or debugged from there.
*/

/** What the child writes into the pipe for $read, with the configuration of this process put back. */
function answerOfChild(Closure $read): mixed
{
    $default = config('database.default');
    $pipe = fopen('php://memory', 'w+');
    (new ReflectionMethod(LiveDatabase::class, 'answer'))->invoke(new LiveDatabase(apart: true), $pipe, $read);
    config(['database.default' => $default]);
    DB::purge('live');
    rewind($pipe);

    return json_decode((string) stream_get_contents($pipe), true);
}

it('reads in the child on a connection of its own, with timeouts on the server', function () {
    $answer = answerOfChild(fn () => [DB::getDefaultConnection(), DB::scalar('show statement_timeout'), DB::scalar('show lock_timeout')]);

    expect($answer)->toBe(['value' => ['live', '2s', '2s']]);
});

it('answers the class of what the read threw in the child', function () {
    expect(answerOfChild(fn () => throw new LogicException('address@example.invalid')))->toBe(['failed' => 'LogicException']);
});

it('puts the check of the sockets on the event loop of the server', function () {
    $every = null;
    $check = null;
    $loop = Mockery::mock(LoopInterface::class);
    $loop->shouldReceive('addPeriodicTimer')->once()->andReturnUsing(function (int $seconds, Closure $callback) use (&$every, &$check) {
        [$every, $check] = [$seconds, $callback];

        return Mockery::mock(TimerInterface::class);
    });
    // What `reverb:start` binds for the server process; this process has no server.
    app()->singleton(ChannelManager::class, ArrayChannelManager::class);

    SocketSweep::schedule($loop);
    $check();

    expect($every)->toBe(SocketSweep::EVERY_SECONDS);
});

/** The restart check of `reverb:start` on a loop of its own: [the check the timer runs, how often the server was stopped]. */
function restartCheck(LiveDatabase $database): array
{
    app()->instance(LiveDatabase::class, $database);
    $stops = new ArrayObject;
    $server = Mockery::mock(Server::class);
    $server->shouldReceive('stop')->andReturnUsing(fn () => $stops->append(true));
    $check = null;
    $loop = Mockery::mock(LoopInterface::class);
    $loop->shouldReceive('addPeriodicTimer')->once()->andReturnUsing(function (int $seconds, Closure $callback) use (&$check) {
        $check = $callback;

        return Mockery::mock(TimerInterface::class);
    });
    $command = new StartLiveServer;
    $command->setLaravel(app());
    (new ReflectionProperty($command, 'components'))->setValue($command, new Factory(new OutputStyle(new ArrayInput([]), new NullOutput)));
    (new ReflectionMethod($command, 'ensureRestartCommandIsRespected'))->invoke($command, $server, $loop, '127.0.0.1', '8081');

    return [$check, $stops];
}

it('stops the server for a new restart signal only', function () {
    [$check, $stops] = restartCheck(new LiveDatabase);

    $check();
    $before = count($stops);
    Cache::forever('laravel:reverb:restart', 1);
    $check();

    expect([$before, count($stops)])->toBe([0, 1]);
});

it('keeps the server while the restart signal cannot be read, and takes the first one it reads as known', function () {
    $broken = true;
    $database = new LiveDatabase;
    Cache::shouldReceive('get')->andReturnUsing(function () use (&$broken) {
        return $broken ? throw new RuntimeException('gone') : 7;
    });
    [$check, $stops] = restartCheck($database);

    $check();
    $broken = false;
    $check();
    $check();

    expect(count($stops))->toBe(0);
});

it('names the class of a failed read, never its message', function () {
    $database = new LiveDatabase(apart: true);

    [$failed] = timed($database, fn () => throw new LogicException('address@example.invalid'));
    [$next] = timed($database, fn () => ['asked']);

    expect($failed)->toBe('The database read failed: LogicException')
        ->and($next)->toBe(['asked']);
});
