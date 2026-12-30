<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Database\Backup\DatabaseRestorer;
use App\Database\Backup\DatabaseSwap;
use App\Database\Backup\RestoreFailed;
use App\Database\PostgresMigrationLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;

// tesserarr:restore when the server ends the maintenance session in the middle,
// and databases whose names are too long to be told apart by their beginning.
// The session is really ended with pg_terminate_backend; scripts/smoke/migrate.sh
// does the same, and restarts the server, around a real pg_restore.

/** A swap whose maintenance session is ended at the step it is told. */
final class CutOffSwap extends DatabaseSwap
{
    private int $renames = 0;

    private int $opens = 0;

    public bool $unreachable = false;

    public function __construct(array $connection, private readonly string $at)
    {
        parent::__construct($connection);
    }

    public function cut(): void
    {
        $row = (array) $this->maintenance()->selectOne('select pg_backend_pid() as pid');
        $other = serverSession();
        $other->query('select pg_terminate_backend('.(int) $row['pid'].', 5000)');
    }

    public function reconnect(): void
    {
        if ($this->unreachable) {
            throw new RuntimeException('no server');
        }
        parent::reconnect();
    }

    public function open(): void
    {
        if ($this->at === 'open' && ++$this->opens === 1) {
            $this->cut();
        }
        parent::open();
    }

    public function swap(string $replacement, string $kept): void
    {
        if ($this->at === 'copy removed') {
            // The lock is gone with the session, and another run tidies up.
            $this->cut();
            serverSession()->exec("drop database {$replacement}");
        }
        parent::swap($replacement, $kept);
        if ($this->at === 'committed') {
            throw new RuntimeException('the connection broke after the commit');
        }
    }

    protected function rename(string $from, string $to): void
    {
        parent::rename($from, $to);
        if ($this->at === 'rename' && ++$this->renames === 1) {
            $this->cut();
        }
    }
}

function serverSession(): PDO
{
    $config = config('database.connections.pgsql');

    return new PDO(sprintf('pgsql:host=%s;port=%s;dbname=postgres', $config['host'], $config['port']), (string) $config['username'], (string) $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/** @return array<string, bool> database name => accepts connections */
function serverDatabases(string $prefix): array
{
    $query = serverSession()->prepare('select datname, datallowconn from pg_database where datname like ? order by datname');
    $query->execute([$prefix.'%']);

    return $query->fetchAll(PDO::FETCH_KEY_PAIR);
}

beforeEach(function () {
    Sleep::fake();
    $this->backupDir = sys_get_temp_dir().'/tesserarr-cut-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->backupDir);
    config(['tesserarr.backup.dir' => $this->backupDir]);
    $this->dump = 'pre-migrate-20261201T101500.000001Z-aaaaaaaa-0.1.0.dump';
    file_put_contents($this->backupDir.'/'.$this->dump, 'dump');
    $this->live = 'cut_test_'.bin2hex(random_bytes(4));
    serverSession()->exec("create database {$this->live} template template0");

    $this->restorer = new class implements DatabaseRestorer
    {
        public ?Closure $during = null;

        public bool $fails = false;

        public function verify(string $path): void {}

        public function restore(string $path, string $database): void
        {
            if ($this->during !== null) {
                ($this->during)();
            }
            if ($this->fails) {
                throw new RestoreFailed('pg_restore exited with code 1');
            }
        }
    };
    app()->instance(DatabaseRestorer::class, $this->restorer);
});

afterEach(function () {
    foreach (array_keys(serverDatabases($this->live)) as $name) {
        serverSession()->exec("drop database {$name} with (force)");
    }
    File::deleteDirectory($this->backupDir);
});

function cutOff(object $test, string $at): CutOffSwap
{
    $swap = new CutOffSwap(['database' => $test->live] + config('database.connections.pgsql'), $at);
    app()->instance(DatabaseSwap::class, $swap);

    return $swap;
}

it('asks again over a new connection and opens the database', function (string $at) {
    $swap = cutOff($this, $at);
    if ($at === 'load') {
        $this->restorer->during = $swap->cut(...);
    }
    $this->restorer->fails = $at === 'open';

    $this->artisan('tesserarr:restore', ['file' => $this->dump])
        ->expectsOutputToContain('The database in use is unchanged and open.')
        ->assertExitCode(1);

    expect(serverDatabases($this->live))->toBe([$this->live => true]);
})->with(['while the backup loads' => 'load', 'between the two renames' => 'rename', 'before opening it again' => 'open']);

it('says that the swap took place when the connection broke after it', function () {
    cutOff($this, 'committed');

    $this->artisan('tesserarr:restore', ['file' => $this->dump])
        ->expectsOutputToContain('The databases were swapped all the same')
        ->doesntExpectOutputToContain('unchanged')
        ->assertExitCode(1);

    expect(serverDatabases($this->live))->toHaveCount(2)->each->toBeTrue();
});

it('does not swap once the session that holds the lock is gone', function () {
    // The application's own wiring, only aimed at the test database.
    app()->extend(DatabaseSwap::class, fn () => new DatabaseSwap(['database' => $this->live] + config('database.connections.pgsql')));
    $this->restorer->during = function () {
        $query = serverSession()->prepare("select pid from pg_locks where locktype = 'advisory' and granted and classid = ? and objid = hashtext(?)::oid");
        $query->execute([PostgresMigrationLock::KEY, $this->live]);
        serverSession()->query('select pg_terminate_backend('.(int) $query->fetchColumn().', 5000)');
    };

    $this->artisan('tesserarr:restore', ['file' => $this->dump])
        ->expectsOutputToContain('The database in use is unchanged and open.')
        ->assertExitCode(1);

    expect(serverDatabases($this->live))->toBe([$this->live => true]);
});

it('leaves the database to a run that took the lock after the connection was lost', function () {
    $swap = cutOff($this, 'load');
    $other = serverSession();
    $this->restorer->during = function () use ($swap, $other) {
        $swap->cut();
        // The server's session is gone and its lock with it: another restore
        // gets the lock and closes the database while it loads.
        $other->query('select pg_advisory_lock('.PostgresMigrationLock::KEY.", hashtext('{$this->live}'))");
        $other->exec("alter database {$this->live} allow_connections false");
    };

    $this->artisan('tesserarr:restore', ['file' => $this->dump])
        ->expectsOutputToContain('has started meanwhile and looks after it now')
        ->doesntExpectOutputToContain('unchanged and open')
        ->assertExitCode(1);

    expect(serverDatabases($this->live))->toBe([$this->live => false]);
});

it('does not take the copy of an earlier run of the same second for its own swap', function () {
    $this->travelTo(Carbon::parse('2026-12-01 10:15:00', 'UTC'));
    cutOff($this, 'never');
    $this->restorer->during = fn () => serverSession()->exec("create database {$this->live}_before_20261201101500 template template0");

    $this->artisan('tesserarr:restore', ['file' => $this->dump])
        ->expectsOutputToContain('The database in use is unchanged and open.')
        ->doesntExpectOutputToContain('swapped all the same')
        ->assertExitCode(1);

    expect(serverDatabases($this->live))->toBe([$this->live => true, $this->live.'_before_20261201101500' => true]);
});

it('does not report a swap when only its copy is gone', function () {
    cutOff($this, 'copy removed');

    $this->artisan('tesserarr:restore', ['file' => $this->dump])
        ->expectsOutputToContain('The database in use is unchanged and open.')
        ->doesntExpectOutputToContain('swapped all the same')
        ->assertExitCode(1);

    expect(serverDatabases($this->live))->toBe([$this->live => true]);
});

it('refuses before it loads anything when the name to keep the database under is taken', function () {
    $this->travelTo(Carbon::parse('2026-12-01 10:15:00', 'UTC'));
    cutOff($this, 'never');
    serverSession()->exec("create database {$this->live}_before_20261201101500 template template0");

    $this->artisan('tesserarr:restore', ['file' => $this->dump])
        ->expectsOutputToContain('exists already; run the command again. Nothing was changed.')
        ->assertExitCode(1);

    expect(serverDatabases($this->live))->toHaveCount(2)->each->toBeTrue();
});

it('names what is closed and how to open it when the server does not come back', function () {
    $swap = cutOff($this, 'load');
    $this->restorer->during = function () use ($swap) {
        $swap->cut();
        $swap->unreachable = true;
    };

    $this->artisan('tesserarr:restore', ['file' => $this->dump])
        ->expectsOutputToContain("The database {$this->live} may be closed for new connections")
        ->expectsOutputToContain("alter database \"{$this->live}\" allow_connections true")
        ->doesntExpectOutputToContain('unchanged')
        ->assertExitCode(1);
    expect(serverDatabases($this->live)[$this->live])->toBeFalse();
    Sleep::assertSleptTimes(29);

    // The server is back: listing the backups opens the database and names the copy.
    $swap->unreachable = false;
    $swap->reconnect();
    $this->artisan('tesserarr:restore')
        ->expectsOutputToContain('it is open again')
        ->expectsOutputToContain($this->live.'_restore_')
        ->assertExitCode(0);
    expect(serverDatabases($this->live)[$this->live])->toBeTrue();
});

it('leaves a database closed while another restore or a migration runs', function () {
    serverSession()->exec("alter database {$this->live} allow_connections false");
    $holder = serverSession();
    $holder->query('select pg_advisory_lock('.PostgresMigrationLock::KEY.", hashtext('{$this->live}'))");
    cutOff($this, 'never');

    $this->artisan('tesserarr:restore')->assertExitCode(0);

    expect(serverDatabases($this->live)[$this->live])->toBeFalse();
});

it('tells the copies of two databases with the same long beginning apart', function () {
    $start = 'cut_long_'.str_repeat('x', 40);
    $first = new DatabaseSwap(['database' => $start.'_one'] + config('database.connections.pgsql'));
    $second = new DatabaseSwap(['database' => $start.'_two'] + config('database.connections.pgsql'));
    $copy = $first->restoreName('20261201101500');
    $kept = $first->keptName('20261201101500');
    foreach ([$copy, $kept] as $name) {
        serverSession()->exec("create database {$name} template template0");
    }

    try {
        expect(strlen($copy))->toBeLessThanOrEqual(63)
            ->and($first->leftovers())->toBe([$copy])
            ->and($first->kept())->toBe([$kept])
            ->and($second->leftovers())->toBe([])
            ->and($second->kept())->toBe([]);
    } finally {
        serverSession()->exec("drop database {$copy}");
        serverSession()->exec("drop database {$kept}");
    }
});
