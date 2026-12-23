<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Support\ChildLockWait;

/*
| ChildLockWait answers "is THIS child blocked behind the lock I hold", not "is anybody blocked".
| Two children block on the same lock here; only the one whose application name is asked for counts.
*/

/**
 * A child process whose database session carries $name and blocks on an advisory lock that the
 * holder connection owns. PGAPPNAME is read by libpq, the same way the child of ConfirmLockOrderTest
 * gets its name.
 */
function blockedChild(string $name, int $key): InvokedProcess
{
    $config = config('database.connections.'.config('database.default'));
    $code = '$p = new PDO("pgsql:host=".getenv("LOCK_TEST_HOST").";port=".getenv("LOCK_TEST_PORT").";dbname=".getenv("LOCK_TEST_DB"), getenv("LOCK_TEST_USER"), getenv("LOCK_TEST_PASS"));'
        .'$p->query("select pg_advisory_lock(".(int) getenv("LOCK_TEST_KEY").")");';

    return Process::timeout(60)->env([
        'PGAPPNAME' => $name,
        'LOCK_TEST_HOST' => (string) $config['host'],
        'LOCK_TEST_PORT' => (string) $config['port'],
        'LOCK_TEST_DB' => (string) $config['database'],
        'LOCK_TEST_USER' => (string) $config['username'],
        'LOCK_TEST_PASS' => (string) $config['password'],
        'LOCK_TEST_KEY' => (string) $key,
    ])->start([PHP_BINARY, '-r', $code]);
}

beforeEach(function () {
    config(['database.connections.lock_holder' => config('database.connections.'.config('database.default'))]);
    DB::purge('lock_holder');
    $this->holder = DB::connection('lock_holder');
    $this->key = crc32('child-lock-wait-test');
    $this->holder->select('select pg_advisory_lock(?)', [$this->key]);
    $this->children = [];
});

afterEach(function () {
    $this->holder->select('select pg_advisory_unlock_all()');
    foreach ($this->children as $child) {
        $child->wait();
    }
    $this->holder->disconnect();
    DB::purge('lock_holder');
});

it('sees the child with the asked-for application name blocked behind the holder', function () {
    $this->children[] = blockedChild('child-wait-own', $this->key);

    $outcome = ChildLockWait::until($this->holder, 'child-wait-own', fn () => $this->children[0]->running(), 30.0);

    expect($outcome)->toBeNull();
});

it('sees the blocked child while the holder polls inside its own transaction', function () {
    // The resend of ConfirmLockOrderTest holds a transaction. Inside one, pg_stat_activity is a snapshot
    // taken at the first read; a child that blocks after that read must still be seen.
    $this->holder->beginTransaction();
    $this->holder->select('select count(*) from pg_stat_activity');
    $this->children[] = blockedChild('child-wait-own', $this->key);

    $outcome = ChildLockWait::until($this->holder, 'child-wait-own', fn () => $this->children[0]->running(), 30.0);
    $this->holder->rollBack();

    expect($outcome)->toBeNull();
});

it('does not take the blocked session of another application for its own child', function () {
    // A leftover waiter of some other test: blocked on the same lock, but not our child.
    $this->children[] = blockedChild('child-wait-stray', $this->key);
    // Wait until the stray really is blocked, so the negative case below cannot pass for lack of time.
    expect(ChildLockWait::until($this->holder, 'child-wait-stray', fn () => true, 30.0))->toBeNull();

    $outcome = ChildLockWait::until($this->holder, 'child-wait-own', fn () => true, 0.3);

    expect($outcome)->toBe(ChildLockWait::TIMED_OUT);
});

it('stops waiting when the child ended before it blocked', function () {
    $outcome = ChildLockWait::until($this->holder, 'child-wait-own', fn () => false, 30.0);

    expect($outcome)->toBe(ChildLockWait::CHILD_ENDED);
});
