<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Broadcasting\ConnectionTestProgress;
use App\Broadcasting\ConnectionTestStepStarted;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionTester;
use App\Connections\ConnectionTestRun;
use App\Connections\TestNextConnection;
use App\Mfa\SignInEpoch;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/*
| "Alle testen" of the status page (task P12): one run from the click to its end, one short job per connection on the
| queue of the mail worker, the lock that belongs to the run, a result for each connection, and an honest end when the
| queue or the worker is gone.
*/

const TEST_ALL_URL = '/api/v1/app/connections/test-all';

function testAllHeaders(): array
{
    return ['X-Requested-With' => 'tesserarr'];
}

/** Two connections and the run over them, as the request makes it; the first step is the one to run. */
function startedRun(int $count = 2): array
{
    $ids = [];
    for ($i = 1; $i <= $count; $i++) {
        $ids[] = connectionOf(ConnectionKind::Sonarr, ['slug' => "sonarr-$i", 'name' => "Sonarr $i", 'base_url' => "http://sonarr-$i.example.invalid:8989"])->id;
    }

    return [ConnectionTestRun::begin($ids), $ids];
}

/** $epoch: the sign-in number the account had at the start of the run, by default the one it has now. */
function runStep(string $run, int $user, int $index, ?int $epoch = null): void
{
    $epoch ??= (int) User::query()->whereKey($user)->value('sign_in_epoch');
    (new TestNextConnection($run, $user, $index, $epoch))->handle(app(ConnectionTester::class));
}

beforeEach(function () {
    config(['broadcasting.default' => 'null']);
});

it('starts one run at the click, shows it waiting at once, and queues its first step on the default queue', function () {
    Queue::fake();
    $operator = User::factory()->operator()->create();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A']);
    connectionOf(ConnectionKind::Radarr, ['slug' => 'radarr-a', 'name' => 'Radarr A']);

    $this->actingAs($operator)->postJson(TEST_ALL_URL, [], testAllHeaders())->assertStatus(202)->assertJson(['started' => true, 'total' => 2]);

    Queue::assertPushed(TestNextConnection::class, fn (TestNextConnection $job) => $job->userId === $operator->id && $job->index === 0 && $job->connection === null && $job->queue === null);
    expect(ConnectionTestRun::progress())->toBe(['state' => 'waiting', 'total' => 2, 'done' => 0, 'current' => null, 'pending' => ['sonarr-a', 'radarr-a']])
        ->and(AuditEntry::query()->where('action', AuditAction::ConnectionsTestedAll->value)->count())->toBe(1);
});

it('ends before the next step when who started it is locked, their sign-in was taken back, or the right is gone', function ($end) {
    Queue::fake();
    Http::fake();
    $operator = User::factory()->operator()->create();
    [$run] = startedRun();
    $epoch = $operator->sign_in_epoch;
    $end($operator);

    runStep($run, $operator->id, 0, $epoch);

    Http::assertNothingSent();
    Queue::assertNotPushed(TestNextConnection::class);
    expect(AuditEntry::query()->where('action', AuditAction::ConnectionTested->value)->count())->toBe(0);
})->with([
    'locked' => [fn () => fn (User $user) => $user->forceFill(['locked_at' => now()])->save()],
    'taken back' => [fn () => fn (User $user) => SignInEpoch::raise($user)],
    'no longer allowed to manage connections' => [fn () => fn (User $user) => $user->syncRoles([Roles::USER])],
]);

it('refuses a second run while one waits or runs, and starts nothing', function () {
    Queue::fake();
    $operator = User::factory()->operator()->create();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A']);

    $this->actingAs($operator)->postJson(TEST_ALL_URL, [], testAllHeaders())->assertStatus(202);
    $this->actingAs($operator)->postJson(TEST_ALL_URL, [], testAllHeaders())->assertStatus(409)->assertJson(['error' => 'test_running']);

    Queue::assertPushed(TestNextConnection::class, 1);
});

it('starts nothing when there is no connection', function () {
    Queue::fake();

    $this->actingAs(User::factory()->operator()->create())->postJson(TEST_ALL_URL, [], testAllHeaders())->assertOk()->assertJson(['started' => false, 'total' => 0]);

    Queue::assertNothingPushed();
    expect(ConnectionTestRun::progress())->toBeNull();
});

it('is for somebody who may change connections only', function () {
    Queue::fake();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A']);

    $this->actingAs(accountWithCustomRole(Permission::StatusView))->postJson(TEST_ALL_URL, [], testAllHeaders())->assertForbidden();
    auth()->guard('web')->logout();
    $this->postJson(TEST_ALL_URL, [], testAllHeaders())->assertUnauthorized();

    Queue::assertNothingPushed();
    expect(ConnectionTestRun::progress())->toBeNull();
});

it('gives the run up again when its first step could not be queued', function () {
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A']);
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));

    $this->actingAs(User::factory()->operator()->create())->postJson(TEST_ALL_URL, [], testAllHeaders())->assertStatus(500);

    expect(ConnectionTestRun::progress())->toBeNull()->and(ConnectionTestRun::result())->toBeNull();
});

it('tests every connection in turn, one job each, announces each step and ends as done', function () {
    Queue::fake();
    $announced = [];
    foreach ([ConnectionTestProgress::class, ConnectionTestStepStarted::class] as $class) {
        Event::listen($class, function (ConnectionTestProgress $e) use (&$announced): void {
            $announced[] = [$e->done, $e->total];
        });
    }
    Http::fake(['*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.11'), 200)]);
    $operator = User::factory()->operator()->create();
    [$run] = startedRun();

    runStep($run, $operator->id, 0);
    expect(ConnectionTestRun::progress())->toBe(['state' => 'running', 'total' => 2, 'done' => 1, 'current' => null, 'pending' => ['sonarr-2']]);
    Queue::assertPushed(TestNextConnection::class, fn (TestNextConnection $job) => $job->index === 1);

    runStep($run, $operator->id, 1);

    expect(Connection::query()->whereNotNull('last_checked_at')->count())->toBe(2)
        ->and(AuditEntry::query()->where('action', AuditAction::ConnectionTested->value)->count())->toBe(2)
        ->and(ConnectionTestRun::progress())->toBeNull()
        ->and(ConnectionTestRun::result())->toBe(['outcome' => 'done', 'total' => 2, 'done' => 2]);
    Queue::assertPushed(TestNextConnection::class, 1);
    expect($announced)->toBe([[0, 2], [1, 2], [0, 0]]);
});

it('goes on with the others when one test fails or the live server is down', function () {
    Queue::fake();
    config(['broadcasting.default' => 'reverb']);
    Http::fake([
        'sonarr-1.example.invalid:8989/*' => fn () => throw new RuntimeException('the transport broke'),
        '*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.11'), 200),
    ]);
    $operator = User::factory()->operator()->create();
    [$run, $ids] = startedRun();

    runStep($run, $operator->id, 0);
    runStep($run, $operator->id, 1);

    expect(Connection::query()->find($ids[1])->last_checked_at)->not->toBeNull()
        ->and(ConnectionTestRun::result()['outcome'])->toBe('done');
});

it('does nothing for a run that is not the one that exists, and queues no further step', function () {
    Queue::fake();
    $operator = User::factory()->operator()->create();
    [$run, $ids] = startedRun();

    runStep('another-run', $operator->id, 0);

    Queue::assertNothingPushed();
    expect(Connection::query()->find($ids[0])->last_checked_at)->toBeNull()->and(ConnectionTestRun::progress()['state'])->toBe('waiting');
});

it('ends a run whose worker died as cancelled, and tells the page', function () {
    Queue::fake();
    $operator = User::factory()->operator()->create();
    [$run] = startedRun();
    runStep($run, $operator->id, 0);

    Carbon::setTestNow(now()->addSeconds(ConnectionTestRun::STALE_SECONDS + 1));

    expect(ConnectionTestRun::progress())->toBeNull()
        ->and(ConnectionTestRun::result())->toBe(['outcome' => 'cancelled', 'total' => 2, 'done' => 1]);
    // The step that comes late finds no run and does nothing.
    runStep($run, $operator->id, 1);
    Queue::assertPushed(TestNextConnection::class, 1);
    Carbon::setTestNow();
});

it('tells the page that a run which never began did not start, and frees the button', function () {
    [$run] = startedRun();
    expect(ConnectionTestRun::progress()['state'])->toBe('waiting');

    Carbon::setTestNow(now()->addSeconds(ConnectionTestRun::NOT_STARTED_AFTER + 1));

    expect(ConnectionTestRun::progress())->toBeNull()
        ->and(ConnectionTestRun::result())->toBe(['outcome' => 'not_started', 'total' => 2, 'done' => 0]);
    expect(ConnectionTestRun::begin([1]))->not->toBeNull();
    Carbon::setTestNow();
});

it('keeps the lock while a run waits, however long the first step takes to begin', function () {
    [$run] = startedRun();

    Carbon::setTestNow(now()->addSeconds(ConnectionTestRun::NOT_STARTED_AFTER - 60));

    expect(ConnectionTestRun::begin([1]))->toBeNull()->and(ConnectionTestRun::progress()['state'])->toBe('waiting');
    Carbon::setTestNow();
});

it('ends a run as cancelled when a step fails, and leaves a newer run alone', function () {
    [$run] = startedRun();

    (new TestNextConnection('an-older-run', 1, 0))->failed(new RuntimeException('late'));
    expect(ConnectionTestRun::progress())->not->toBeNull();

    (new TestNextConnection($run, 1, 0))->failed(new RuntimeException('killed'));
    expect(ConnectionTestRun::progress())->toBeNull()->and(ConnectionTestRun::result()['outcome'])->toBe('cancelled');
});

it('ends a run as cancelled when the next step cannot be queued', function () {
    $operator = User::factory()->operator()->create();
    [$run] = startedRun();
    Http::fake(['*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.11'), 200)]);
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));

    runStep($run, $operator->id, 0);

    expect(ConnectionTestRun::progress())->toBeNull()->and(ConnectionTestRun::result())->toBe(['outcome' => 'cancelled', 'total' => 2, 'done' => 1]);
});

it('names the connections whose test has not begun, in the order of the run', function () {
    Queue::fake();
    [$run] = startedRun(4);

    ConnectionTestRun::step($run, 1, 'sonarr-2');

    expect(ConnectionTestRun::progress()['pending'])->toBe(['sonarr-3', 'sonarr-4']);
    ConnectionTestRun::step($run, 3, null);
    expect(ConnectionTestRun::progress()['pending'])->toBe(['sonarr-4']);
});

it('forgets the end of the last run when a new one starts', function () {
    Queue::fake();
    [$run] = startedRun();
    ConnectionTestRun::finish($run, 'done');
    expect(ConnectionTestRun::result())->not->toBeNull();

    ConnectionTestRun::begin([1]);

    expect(ConnectionTestRun::result())->toBeNull();
});

it('announces the progress through the queue, so neither the click nor a step waits for Reverb', function () {
    Queue::fake();
    $operator = User::factory()->operator()->create();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A']);

    $this->actingAs($operator)->postJson(TEST_ALL_URL, [], testAllHeaders())->assertStatus(202);

    expect(new ConnectionTestProgress(0, 1))->toBeInstanceOf(ShouldBroadcast::class)->not->toBeInstanceOf(ShouldBroadcastNow::class);
    Queue::assertPushed(BroadcastEvent::class, fn (BroadcastEvent $job) => $job->event instanceof ConnectionTestProgress);
});

it('lets a Reverb that does not answer hold a worker for a second or two at most', function () {
    // A listener that accepts connections (the kernel does) and never answers. The Pusher client takes the timeout of a
    // request from `options.timeout` (default 30 s); the Guzzle option alone does not limit it.
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    expect($server)->not->toBeFalse();
    [, $port] = explode(':', (string) stream_socket_get_name($server, false));
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.options.host' => '127.0.0.1',
        'broadcasting.connections.reverb.options.port' => (int) $port,
        'broadcasting.connections.reverb.options.scheme' => 'http',
        'broadcasting.connections.reverb.options.useTLS' => false,
    ]);
    app(BroadcastManager::class)->purge('reverb');

    $started = microtime(true);
    try {
        broadcast(new ConnectionTestStepStarted(0, 1));
        $failed = false;
    } catch (Throwable) {
        $failed = true;
    }
    $took = microtime(true) - $started;
    fclose($server);

    expect($failed)->toBeTrue()->and($took)->toBeLessThan(3.0);
});

it('announces the beginning of a step from the step, while the row is still being tested', function () {
    config(['queue.default' => 'database']);
    $seen = [];
    Event::listen(ConnectionTestStepStarted::class, function () use (&$seen): void {
        $seen[] = [ConnectionTestRun::progress()['current'] ?? null, count(Http::recorded())];
    });
    Http::fake(['*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.11'), 200)]);
    $operator = User::factory()->operator()->create();
    [$run] = startedRun(2);
    dispatch(new TestNextConnection($run, $operator->id, 0, $operator->sign_in_epoch));

    $this->artisan('queue:work', ['--once' => true, '--tries' => 1])->assertSuccessful();

    // Seen before the test of the service went out, with the service named: not after the step, from the queue.
    expect($seen)->toBe([['sonarr-1', 0]])
        ->and(ConnectionTestRun::progress()['current'])->toBeNull()
        ->and(DB::table('jobs')->where('payload', 'like', '%ConnectionTestStepStarted%')->count())->toBe(0);
});

it('leaves the announcements of a step out for the rest of the run once the live server did not take one', function () {
    Queue::fake();
    $calls = 0;
    Event::listen(ConnectionTestStepStarted::class, function () use (&$calls): void {
        $calls++;

        throw new RuntimeException('live server down');
    });
    Http::fake(['*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.11'), 200)]);
    $operator = User::factory()->operator()->create();
    [$run] = startedRun(3);

    runStep($run, $operator->id, 0);
    runStep($run, $operator->id, 1);
    runStep($run, $operator->id, 2);

    expect($calls)->toBe(1)->and(ConnectionTestRun::result()['outcome'])->toBe('done');
});

it('tries the announcements again in the next run', function () {
    Queue::fake();
    $calls = 0;
    Event::listen(ConnectionTestStepStarted::class, function () use (&$calls): void {
        $calls++;

        throw new RuntimeException('live server down');
    });
    Http::fake(['*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.11'), 200)]);
    $operator = User::factory()->operator()->create();
    [$first, $ids] = startedRun(1);
    runStep($first, $operator->id, 0);
    $second = ConnectionTestRun::begin($ids);
    runStep($second, $operator->id, 0);

    expect($calls)->toBe(2);
});

it('lets a run that was given up make room for the next one, also without a page that asks', function () {
    Queue::fake();
    $operator = User::factory()->operator()->create();
    [$run] = startedRun();
    expect($run)->not->toBeNull();

    $this->actingAs($operator)->postJson(TEST_ALL_URL, [], testAllHeaders())->assertStatus(409);

    Carbon::setTestNow(now()->addSeconds(ConnectionTestRun::NOT_STARTED_AFTER + 1));
    $this->actingAs($operator)->postJson(TEST_ALL_URL, [], testAllHeaders())->assertStatus(202);
    Carbon::setTestNow();
});

it('does not give up a run whose next step is still in the queue, and does once the queue has lost it', function () {
    config(['queue.default' => 'database']);
    Queue::fake();
    $operator = User::factory()->operator()->create();
    [$run] = startedRun();
    runStep($run, $operator->id, 0);
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => 'step of '.$run, 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);

    Carbon::setTestNow(now()->addSeconds(ConnectionTestRun::STALE_SECONDS + 60));
    expect(ConnectionTestRun::progress()['state'])->toBe('running');

    DB::table('jobs')->delete();
    expect(ConnectionTestRun::progress())->toBeNull()->and(ConnectionTestRun::result()['outcome'])->toBe('cancelled');
    Carbon::setTestNow();
});

it('asks the database connection the queue is configured on, not the default one', function () {
    config([
        'queue.default' => 'database',
        'queue.connections.database.connection' => 'queue_probe',
        'database.connections.queue_probe' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    ]);
    Schema::connection('queue_probe')->create('jobs', function ($table) {
        $table->bigIncrements('id');
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    Queue::fake();
    $operator = User::factory()->operator()->create();
    [$run] = startedRun();
    runStep($run, $operator->id, 0);
    DB::connection('queue_probe')->table('jobs')->insert(['queue' => 'default', 'payload' => 'step of '.$run, 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);

    Carbon::setTestNow(now()->addSeconds(ConnectionTestRun::STALE_SECONDS + 60));

    expect(ConnectionTestRun::progress()['state'])->toBe('running');
    Carbon::setTestNow();
});

it('tells the page that a running run was cancelled when it is given up after the longest wait', function () {
    config(['queue.default' => 'database']);
    Queue::fake();
    $operator = User::factory()->operator()->create();
    [$run] = startedRun(3);
    runStep($run, $operator->id, 0);
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => 'step of '.$run, 'attempts' => 1, 'reserved_at' => now()->getTimestamp(), 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);

    Carbon::setTestNow(now()->addSeconds(ConnectionTestRun::STEP_SECONDS + 1));

    expect(ConnectionTestRun::progress())->toBeNull()
        ->and(ConnectionTestRun::result())->toBe(['outcome' => 'cancelled', 'total' => 3, 'done' => 1]);
    Carbon::setTestNow();
});

it('gives up a run after the longest wait even when the queue still holds a step', function () {
    config(['queue.default' => 'database']);
    Queue::fake();
    [$run] = startedRun();
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => 'x '.$run, 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);

    Carbon::setTestNow(now()->addSeconds(ConnectionTestRun::STEP_SECONDS + 1));

    expect(ConnectionTestRun::progress())->toBeNull()->and(ConnectionTestRun::result()['outcome'])->toBe('not_started');
    Carbon::setTestNow();
});
