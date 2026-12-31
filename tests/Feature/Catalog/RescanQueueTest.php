<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Indexing\IndexRunner;
use App\Indexing\RescanFolder;
use App\Models\User;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;

/*
| The rescan runs in its own queue and holds its lock as an owner (task 21,
| security review L1 and L2): a long rescan must not hold back the security
| mails of the default queue, and a job gives back only the lock it was
| started with.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
});

function askRescan(User $by, $share, string $path = 'Serien')
{
    return test()->actingAs($by)->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/shares/'.$share->id.'/rescan', ['path' => $path]);
}

it('runs a rescan on its own connection and queue, away from the mails', function () {
    Queue::fake();
    $share = indexedShare(['Serien']);

    askRescan($this->operator, $share)->assertStatus(202);

    Queue::assertPushedOn('rescans', RescanFolder::class);
    $job = (new RescanFolder(1, ''));
    expect($job->connection)->toBe('rescans')->and($job->queue)->toBe('rescans');
});

it('keeps a rescan reserved for longer than it may run, on its own connection only', function () {
    $longest = (new RescanFolder(1, ''))->timeout;

    expect((int) config('queue.connections.rescans.retry_after'))->toBeGreaterThan($longest);
});

it('leaves the default connections short, so that a crashed mail job is tried again soon', function () {
    foreach (['database', 'redis'] as $connection) {
        expect((int) config("queue.connections.{$connection}.retry_after"))->toBeLessThanOrEqual(90);
    }
    // The rescan connection is the only long one.
    expect((int) config('queue.connections.rescans.retry_after'))->toBeGreaterThan(90);
});

it('starts a worker for each queue and restarts one that ends without touching the other', function () {
    // A stand-in for php: the mail worker runs for a minute, the rescan worker ends at once. The entrypoint must start
    // the rescan worker again and leave the mail worker alone (it may be in the middle of a job), and must not end.
    $bin = sys_get_temp_dir().'/t-entry-'.bin2hex(random_bytes(4));
    mkdir($bin);
    file_put_contents($bin.'/php', "#!/bin/sh\necho \"started: \$*\" >> \"\$T_LOG\"\ncase \"\$*\" in *rescans*) exit 3;; *) exec sleep 60;; esac\n");
    chmod($bin.'/php', 0755);
    $log = $bin.'/log';
    touch($log);

    $process = new Process(['sh', dirname(__DIR__, 3).'/docker/entrypoint.sh', 'worker'], env: ['PATH' => $bin.':'.getenv('PATH'), 'T_LOG' => $log, 'TESSERARR_ROLE' => 'central', 'QUEUE_CONNECTION' => 'database', 'DB_QUEUE_CONNECTION' => false]);
    $process->setTimeout(30);
    $process->start();
    sleep(4);
    $running = $process->isRunning();
    $process->stop(3, SIGTERM);

    $lines = explode("\n", trim((string) file_get_contents($log)));
    $mail = array_values(array_filter($lines, fn ($l) => ! str_contains($l, 'rescans')));
    $rescans = array_values(array_filter($lines, fn ($l) => str_contains($l, 'rescans')));
    expect($running)->toBeTrue()
        ->and($mail)->toHaveCount(1)
        ->and($mail[0])->toBe('started: /app/artisan queue:work --sleep=3 --tries=3 --max-time=3600')
        ->and(count($rescans))->toBeGreaterThanOrEqual(2)
        ->and($rescans[0])->toBe('started: /app/artisan queue:work rescans --sleep=3 --tries=1 --max-time=3600 --queue=rescans');
    @unlink($bin.'/php');
    @unlink($log);
    @rmdir($bin);
});

it('starts a worker for the notices only where the queue is not a table of the database of the application', function (array $env, int $expected) {
    $bin = sys_get_temp_dir().'/t-notice-'.bin2hex(random_bytes(4));
    mkdir($bin);
    file_put_contents($bin.'/php', "#!/bin/sh\necho \"started: \$*\" >> \"\$T_LOG\"\nexec sleep 60\n");
    chmod($bin.'/php', 0755);
    $log = $bin.'/log';
    touch($log);

    $process = new Process(['sh', dirname(__DIR__, 3).'/docker/entrypoint.sh', 'worker'], env: [...$env, 'PATH' => $bin.':'.getenv('PATH'), 'T_LOG' => $log, 'TESSERARR_ROLE' => 'central']);
    $process->setTimeout(30);
    $process->start();
    sleep(2);
    $process->stop(3, SIGTERM);

    $notices = preg_grep('/queue:work notices /', explode("\n", trim((string) file_get_contents($log))));
    expect($notices)->toHaveCount($expected);
    foreach ($notices as $line) {
        expect($line)->toBe('started: /app/artisan queue:work notices --sleep=3 --tries=3 --max-time=3600 --queue=notices');
    }
    @unlink($bin.'/php');
    @unlink($log);
    @rmdir($bin);
})->with([
    'the database queue' => [['QUEUE_CONNECTION' => 'database', 'DB_QUEUE_CONNECTION' => false], 0],
    'nothing set' => [['QUEUE_CONNECTION' => false, 'DB_QUEUE_CONNECTION' => false], 0],
    'another queue' => [['QUEUE_CONNECTION' => 'redis', 'DB_QUEUE_CONNECTION' => false], 1],
    'a queue in another database' => [['QUEUE_CONNECTION' => 'database', 'DB_QUEUE_CONNECTION' => 'other'], 1],
]);

it('waits for a worker to finish its job when the container is stopped', function () {
    // A stand-in worker that needs two seconds to end after SIGTERM, as a worker does with a job in hand.
    $bin = sys_get_temp_dir().'/t-stop-'.bin2hex(random_bytes(4));
    mkdir($bin);
    file_put_contents($bin.'/php', "#!/bin/sh\ntrap 'sleep 2; echo finished >> \"\$T_LOG\"; exit 0' TERM\necho started >> \"\$T_LOG\"\nsleep 60 &\nwait\n");
    chmod($bin.'/php', 0755);
    $log = $bin.'/log';
    touch($log);

    $process = new Process(['sh', dirname(__DIR__, 3).'/docker/entrypoint.sh', 'worker'], env: ['PATH' => $bin.':'.getenv('PATH'), 'T_LOG' => $log, 'TESSERARR_ROLE' => 'central', 'QUEUE_CONNECTION' => 'redis']);
    $process->setTimeout(30);
    $process->start();
    sleep(2);
    $process->stop(15, SIGTERM);

    // Every worker, the one for the notices too, got the stop and was waited for.
    expect(substr_count((string) file_get_contents($log), 'finished'))->toBe(3);
    @unlink($bin.'/php');
    @unlink($log);
    @rmdir($bin);
});

it('holds the lock of a rescan with an owner that the job carries', function () {
    Queue::fake();
    $share = indexedShare(['Serien']);

    askRescan($this->operator, $share)->assertStatus(202);

    $job = Queue::pushed(RescanFolder::class)->sole();
    expect($job->lockOwner)->not->toBe('')
        // Held: nobody else gets it.
        ->and(Cache::lock(RescanFolder::lockKey($share->id), 10)->get())->toBeFalse()
        // The owner's token opens it, nobody else's.
        ->and(Cache::restoreLock(RescanFolder::lockKey($share->id), 'not-the-owner')->release())->toBeFalse()
        ->and(Cache::restoreLock(RescanFolder::lockKey($share->id), $job->lockOwner)->release())->toBeTrue();
});

it('gives back only its own lock when the job ends', function () {
    $share = indexedShare(['Serien']);
    $mine = Cache::lock(RescanFolder::lockKey($share->id), 7200);
    expect($mine->get())->toBeTrue();

    // A job from an earlier request, whose lock was gone long ago, ends now: it must not free the lock of the newer one.
    (new RescanFolder($share->id, 'Gibtsnicht', 'owner-of-an-earlier-request'))->handle(app(IndexRunner::class));
    (new RescanFolder($share->id, 'Serien', 'owner-of-an-earlier-request'))->failed(new RuntimeException('x'));
    expect(Cache::lock(RescanFolder::lockKey($share->id), 10)->get())->toBeFalse();

    // Its own end frees it, however it ends.
    (new RescanFolder($share->id, 'Gibtsnicht', $mine->owner()))->handle(app(IndexRunner::class));
    expect(Cache::lock(RescanFolder::lockKey($share->id), 10)->get())->toBeTrue();
});

it('gives the lock back when the job fails', function () {
    $share = indexedShare(['Serien']);
    $lock = Cache::lock(RescanFolder::lockKey($share->id), 7200);
    $lock->get();

    (new RescanFolder($share->id, 'Serien', $lock->owner()))->failed(new RuntimeException('x'));

    expect(Cache::lock(RescanFolder::lockKey($share->id), 10)->get())->toBeTrue();
});

it('gives the lock back at once when the job cannot be queued', function () {
    $share = indexedShare(['Serien']);
    $this->mock(Dispatcher::class, fn ($mock) => $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('queue database not reachable')));
    test()->withoutExceptionHandling();

    expect(fn () => askRescan($this->operator, $share))->toThrow(RuntimeException::class);

    // Not 409 for two hours: the next try finds the share free.
    expect(Cache::lock(RescanFolder::lockKey($share->id), 10)->get())->toBeTrue();
});
