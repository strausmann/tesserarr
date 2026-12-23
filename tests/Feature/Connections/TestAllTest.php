<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Broadcasting\ConnectionTestProgress;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionTester;
use App\Connections\ConnectionTestRun;
use App\Connections\TestAllConnections;
use App\Models\User;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
| "Alle testen" of the status page (task P12): one queued run, never two at once, every connection in turn, a
| result for each, and the lock given back however the run ends.
*/

const TEST_ALL_URL = '/api/v1/app/connections/test-all';

function testAllHeaders(): array
{
    return ['X-Requested-With' => 'tesserarr'];
}

it('queues one run on the long-running queue and answers at once', function () {
    Queue::fake();
    $operator = User::factory()->operator()->create();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A']);
    connectionOf(ConnectionKind::Radarr, ['slug' => 'radarr-a', 'name' => 'Radarr A']);

    $this->actingAs($operator)->postJson(TEST_ALL_URL, [], testAllHeaders())->assertStatus(202)->assertJson(['started' => true, 'total' => 2]);

    Queue::assertPushed(TestAllConnections::class, fn (TestAllConnections $job) => $job->userId === $operator->id && $job->connection === 'rescans' && $job->queue === 'rescans');
    expect(AuditEntry::query()->where('action', AuditAction::ConnectionTested->value)->count())->toBe(1);
});

it('refuses a second run while one is queued or running', function () {
    Queue::fake();
    $operator = User::factory()->operator()->create();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A']);

    $this->actingAs($operator)->postJson(TEST_ALL_URL, [], testAllHeaders())->assertStatus(202);
    $this->actingAs($operator)->postJson(TEST_ALL_URL, [], testAllHeaders())->assertStatus(409)->assertJson(['error' => 'test_running']);

    Queue::assertPushed(TestAllConnections::class, 1);
});

it('starts nothing when there is no connection', function () {
    Queue::fake();

    $this->actingAs(User::factory()->operator()->create())->postJson(TEST_ALL_URL, [], testAllHeaders())->assertOk()->assertJson(['started' => false, 'total' => 0]);

    Queue::assertNothingPushed();
    expect(ConnectionTestRun::lock()->get())->toBeTrue();
});

it('is for somebody who may change connections only', function () {
    Queue::fake();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A']);

    $this->actingAs(accountWithCustomRole(Permission::StatusView))->postJson(TEST_ALL_URL, [], testAllHeaders())->assertForbidden();
    auth()->guard('web')->logout();
    $this->postJson(TEST_ALL_URL, [], testAllHeaders())->assertUnauthorized();

    Queue::assertNothingPushed();
});

it('gives the lock back when the run could not be queued', function () {
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A']);
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));

    $this->actingAs(User::factory()->operator()->create())->postJson(TEST_ALL_URL, [], testAllHeaders())->assertStatus(500);

    expect(ConnectionTestRun::lock()->get())->toBeTrue();
});

it('tests every connection in turn, announces each step and gives the lock back', function () {
    config(['broadcasting.default' => 'null']);
    $announced = [];
    Event::listen(ConnectionTestProgress::class, function (ConnectionTestProgress $e) use (&$announced): void {
        $announced[] = [$e->done, $e->total];
    });
    Http::fake(['*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.11'), 200)]);
    $operator = User::factory()->operator()->create();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A', 'base_url' => 'http://sonarr-a.example.invalid:8989']);
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-b', 'name' => 'Sonarr B', 'base_url' => 'http://sonarr-b.example.invalid:8989']);
    $lock = ConnectionTestRun::lock();
    expect($lock->get())->toBeTrue();

    (new TestAllConnections($operator->id, $lock->owner()))->handle(app(ConnectionTester::class));

    expect(Connection::query()->whereNotNull('last_checked_at')->count())->toBe(2)
        ->and(AuditEntry::query()->count())->toBe(2)
        ->and(ConnectionTestRun::progress())->toBeNull()
        ->and(ConnectionTestRun::lock()->get())->toBeTrue();
    // Before the first, before the second, and the end.
    expect($announced)->toBe([[0, 2], [1, 2], [0, 0]]);
});

it('goes on with the others when one test fails or the live server is down, and still gives the lock back', function () {
    // Nothing listens on the live server in the test: the announcement of each step fails, and the run must not care.
    Http::fake([
        'sonarr-a.example.invalid:8989/*' => fn () => throw new RuntimeException('the transport broke'),
        '*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.11'), 200),
    ]);
    $operator = User::factory()->operator()->create();
    $first = connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A', 'base_url' => 'http://sonarr-a.example.invalid:8989']);
    $second = connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-b', 'name' => 'Sonarr B', 'base_url' => 'http://sonarr-b.example.invalid:8989']);
    $lock = ConnectionTestRun::lock();
    $lock->get();

    (new TestAllConnections($operator->id, $lock->owner()))->handle(app(ConnectionTester::class));

    expect($second->fresh()->last_checked_at)->not->toBeNull()
        ->and(ConnectionTestRun::progress())->toBeNull()->and(ConnectionTestRun::lock()->get())->toBeTrue();
});

it('gives the lock back when the job fails, and leaves the lock of a newer run alone', function () {
    $lock = ConnectionTestRun::lock();
    $lock->get();

    (new TestAllConnections(1, $lock->owner()))->failed(new RuntimeException('killed'));
    expect(ConnectionTestRun::lock()->get())->toBeTrue();

    // The first run ran out of time and a second one holds the lock now (the check above took it): the first must not free it.
    (new TestAllConnections(1, 'owner-of-an-older-run'))->failed(new RuntimeException('late'));
    expect(ConnectionTestRun::lock()->get())->toBeFalse();
});

it('stops taking new connections when its time is used up, and still ends cleanly', function () {
    $operator = User::factory()->operator()->create();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A']);
    $lock = ConnectionTestRun::lock();
    $lock->get();

    // A budget below zero is spent before the first connection.
    (new TestAllConnections($operator->id, $lock->owner(), -1))->handle(app(ConnectionTester::class));

    expect(Connection::query()->whereNotNull('last_checked_at')->count())->toBe(0)
        ->and(ConnectionTestRun::progress())->toBeNull()->and(ConnectionTestRun::lock()->get())->toBeTrue()
        ->and(ConnectionTestRun::BUDGET_SECONDS)->toBeLessThan(ConnectionTestRun::LOCK_SECONDS)
        ->and((new TestAllConnections(1, ''))->timeout)->toBeLessThan(ConnectionTestRun::LOCK_SECONDS);
});

it('does nothing when its lock expired while it waited in the queue, and leaves the lock of a newer run alone', function () {
    $operator = User::factory()->operator()->create();
    $connection = connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-a', 'name' => 'Sonarr A']);
    $old = ConnectionTestRun::lock();
    $old->get();
    $oldOwner = $old->owner();
    $old->forceRelease();
    $newer = ConnectionTestRun::lock();
    expect($newer->get())->toBeTrue();

    (new TestAllConnections($operator->id, $oldOwner))->handle(app(ConnectionTester::class));

    expect($connection->fresh()->last_checked_at)->toBeNull()
        ->and(ConnectionTestRun::lock()->get())->toBeFalse();
});
