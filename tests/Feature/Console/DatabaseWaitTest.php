<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Database\Backup\BackupFailed;
use App\Database\Backup\DatabaseDumper;
use App\Database\Backup\DatabaseSwap;
use App\Database\MigrationLock;
use App\Database\PostgresMigrationLock;
use App\Database\ProbeFailed;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\LostConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

// tesserarr:migrate, tesserarr:restore and tesserarr:start when the database is
// not there yet, or goes away: all containers of a stack restarted at once.
// The server is the real PostgreSQL; a gate in front of it
// (tests/Fixtures/database-gate.php) plays the start of its container, and
// sessions are ended with pg_terminate_backend. scripts/smoke/migrate.sh does
// the same with real container restarts.

beforeEach(function () {
    $this->backupDir = sys_get_temp_dir().'/tesserarr-wait-'.bin2hex(random_bytes(6));
    $this->migrationDir = sys_get_temp_dir().'/tesserarr-wait-migrations-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->migrationDir);
    config(['tesserarr.backup.dir' => $this->backupDir]);
    $this->gate = null;
});

afterEach(function () {
    if ($this->gate !== null) {
        proc_terminate($this->gate, 9);
        proc_close($this->gate);
    }
    File::deleteDirectory($this->backupDir);
    File::deleteDirectory($this->migrationDir);
});

/**
 * Points the server side of the commands (wait, lock, restore) at a gate that
 * runs through $phases before it forwards to PostgreSQL.
 */
function behindGate(object $test, string $phases): void
{
    $config = config('database.connections.pgsql');
    $port = closedLocalPort();
    $test->gate = proc_open(
        [PHP_BINARY, base_path('tests/Fixtures/database-gate.php'), (string) $port, (string) $config['host'], (string) $config['port'], $phases],
        [1 => ['pipe', 'w']],
        $pipes,
    );
    expect(fgets($pipes[1]))->toBe("ready\n");
    serverAt(['host' => '127.0.0.1', 'port' => $port, 'sslmode' => 'disable']);
}

/** @param  array<string, mixed>  $overrides */
function serverAt(array $overrides): void
{
    app()->bind(DatabaseSwap::class, fn () => new DatabaseSwap($overrides + config('database.connections.pgsql')));
}

/** Binds a login the server refuses. Its password is drawn per run, so none is written in the repository. */
function serverRefusingLogin(): string
{
    $password = bin2hex(random_bytes(8));
    serverAt(['username' => 'zz_nobody', 'password' => $password]);

    return $password;
}

/** Ends the session that holds the migration lock of the test database, as a server restart does. */
function endLockSession(): void
{
    $config = config('database.connections.pgsql');
    $server = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=postgres', $config['host'], $config['port']), (string) $config['username'], (string) $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $query = $server->prepare("select pid from pg_locks where locktype = 'advisory' and granted and classid = ? and objid = hashtext(?)::oid");
    $query->execute([PostgresMigrationLock::KEY, $config['database']]);
    $pid = (int) $query->fetchColumn();
    expect($pid)->toBeGreaterThan(0);
    $server->query("select pg_terminate_backend({$pid}, 5000)");
}

/** @param  Closure(int, string): void  $dump  gets the number of the call and the path */
function countingDumper(Closure $dump): object
{
    $dumper = new class($dump) implements DatabaseDumper
    {
        public int $calls = 0;

        public function __construct(private Closure $run) {}

        public function dump(string $path): void
        {
            ($this->run)(++$this->calls, $path);
        }
    };
    app()->instance(DatabaseDumper::class, $dumper);

    return $dumper;
}

function waitMigration(string $dir, string $name, string $table, string $before = ''): void
{
    file_put_contents("{$dir}/{$name}.php", "<?php\nreturn new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void { {$before} Illuminate\\Support\\Facades\\DB::statement('create table {$table} (id int)'); } };\n");
    app('migrator')->path($dir);
}

it('waits for a database that starts late, then migrates', function () {
    behindGate($this, 'refuse:1500,forward');

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('Waiting for the database: it refuses connections.')
        ->expectsOutputToContain('Nothing to migrate')
        ->assertExitCode(0);
});

it('keeps waiting while the server restarts, and names each state once', function () {
    behindGate($this, 'refuse:700,starting:700,drop:1200,forward');

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('Waiting for the database: it refuses connections.')
        ->expectsOutputToContain('Waiting for the database: it is starting up or shutting down.')
        ->expectsOutputToContain('Waiting for the database: the connection was lost.')
        ->expectsOutputToContain('Nothing to migrate')
        ->assertExitCode(0);
});

it('gives up at once on a wrong password and prints no credentials', function () {
    $password = serverRefusingLogin();
    $dumper = countingDumper(fn () => null);
    $started = microtime(true);

    $this->artisan('tesserarr:migrate', ['--database-timeout' => 30])
        ->expectsOutputToContain('The database cannot be used: the password was not accepted; nothing was migrated.')
        ->doesntExpectOutputToContain('Waiting for the database')
        ->doesntExpectOutputToContain('zz_nobody')
        ->doesntExpectOutputToContain($password)
        ->doesntExpectOutputToContain((string) config('database.connections.pgsql.host'))
        ->assertExitCode(1);

    expect(microtime(true) - $started)->toBeLessThan(10.0)
        ->and($dumper->calls)->toBe(0);
});

it('stops waiting at the limit', function () {
    serverAt(['host' => '127.0.0.1', 'port' => closedLocalPort()]);
    $dumper = countingDumper(fn () => null);
    $started = microtime(true);

    $this->artisan('tesserarr:migrate', ['--database-timeout' => 2])
        ->expectsOutputToContain('The database did not become available within 2 seconds: it refuses connections; nothing was migrated.')
        ->assertExitCode(1);

    expect(microtime(true) - $started)->toBeGreaterThanOrEqual(2.0)->toBeLessThan(15.0)
        ->and($dumper->calls)->toBe(0);
});

it('keeps its limit when the server connects and then stops answering', function () {
    behindGate($this, 'mute');
    $started = microtime(true);

    $this->artisan('tesserarr:migrate', ['--database-timeout' => 2])
        ->expectsOutputToContain('The database did not become available within 2 seconds: it does not answer; nothing was migrated.')
        ->assertExitCode(1);

    expect(microtime(true) - $started)->toBeLessThan(25.0);
});

it('says why when it cannot ask the server at all', function () {
    $swap = new class(config('database.connections.pgsql')) extends DatabaseSwap
    {
        public function ping(): void
        {
            throw ProbeFailed::noProcess();
        }
    };
    app()->instance(DatabaseSwap::class, $swap);

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('The database cannot be used: no process for the database probe; nothing was migrated.')
        ->assertExitCode(1);
});

it('takes the lock again when it is lost while the backup is written', function (bool $dumpFails) {
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one');
    $dumper = countingDumper(function (int $call, string $path) use ($dumpFails) {
        file_put_contents($path, 'dump');
        if ($call === 1) {
            endLockSession();
            if ($dumpFails) {
                throw new BackupFailed('pg_dump exited with code 1');
            }
        }
    });

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('lost before anything was migrated; starting over')
        ->assertExitCode(0);

    expect($dumper->calls)->toBe(2)
        ->and(Schema::hasTable('wait_one'))->toBeTrue()
        ->and(backupsIn($this->backupDir))->toHaveCount(1)
        ->and(glob($this->backupDir.'/*.partial') ?: [])->toBe([]);
})->with(['the dump succeeds' => false, 'the dump fails with it' => true]);

it('starts over when the connection is lost while it takes the lock', function () {
    $lock = new class implements MigrationLock
    {
        public int $calls = 0;

        public function acquire(int $timeoutSeconds): bool
        {
            if (++$this->calls === 1) {
                throw new LostConnectionException('Lost connection and no reconnector available.');
            }

            return true;
        }

        public function held(): bool
        {
            return true;
        }

        public function release(): void {}
    };
    app()->instance(MigrationLock::class, $lock);

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('starting over')
        ->expectsOutputToContain('Nothing to migrate')
        ->assertExitCode(0);

    expect($lock->calls)->toBe(2);
});

it('gives up when the connection is lost again and again, with nothing migrated', function () {
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one');
    $dumper = countingDumper(function (int $call, string $path) {
        file_put_contents($path, 'dump');
        endLockSession();
    });

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('lost 3 times; nothing was migrated')
        ->assertExitCode(1);

    expect($dumper->calls)->toBe(3)
        ->and(Schema::hasTable('wait_one'))->toBeFalse()
        ->and(glob($this->backupDir.'/*') ?: [])->toBe([]);
});

it('runs no further migration and does not retry once the lock is lost during a migration', function () {
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one', 'endLockSession();');
    waitMigration($this->migrationDir, '2099_01_02_000000_wait_two', 'wait_two');
    $dumper = countingDumper(fn (int $call, string $path) => file_put_contents($path, 'dump'));

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('no further migration was run')
        ->expectsOutputToContain('Migration failed')
        ->doesntExpectOutputToContain('starting over')
        ->assertExitCode(1);

    expect($dumper->calls)->toBe(1)
        ->and(Schema::hasTable('wait_one'))->toBeTrue()
        ->and(Schema::hasTable('wait_two'))->toBeFalse();
});

/**
 * A lock that is there except when $gone says so for the n-th question.
 *
 * @param  Closure(int): bool  $gone
 */
function flickeringLock(Closure $gone): object
{
    $lock = new class($gone) implements MigrationLock
    {
        public int $asked = 0;

        public function __construct(private Closure $gone) {}

        public function acquire(int $timeoutSeconds): bool
        {
            return true;
        }

        public function held(): bool
        {
            return ! ($this->gone)(++$this->asked);
        }

        public function release(): void {}
    };
    app()->instance(MigrationLock::class, $lock);

    return $lock;
}

it('starts over when the lock goes between the last check and the first migration', function () {
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one');
    countingDumper(fn (int $call, string $path) => file_put_contents($path, 'dump'));
    // Questions: before and after the dump, before the call of migrate, before the first migration.
    flickeringLock(fn (int $asked) => $asked === 4);

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('lost before anything was migrated; starting over')
        ->doesntExpectOutputToContain('Migration failed')
        ->doesntExpectOutputToContain('To go back')
        ->assertExitCode(0);

    expect(Schema::hasTable('wait_one'))->toBeTrue();
});

it('says nothing was migrated when the lock is gone at every first migration', function () {
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one');
    countingDumper(fn (int $call, string $path) => file_put_contents($path, 'dump'));
    flickeringLock(fn (int $asked) => $asked % 4 === 0);

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('lost 3 times; nothing was migrated')
        ->doesntExpectOutputToContain('Migration failed')
        ->doesntExpectOutputToContain('To go back')
        ->assertExitCode(1);

    expect(Schema::hasTable('wait_one'))->toBeFalse();
});

it('starts over when the migrator loses its connection before the first migration', function () {
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one');
    countingDumper(fn (int $call, string $path) => file_put_contents($path, 'dump'));
    $calls = 0;
    Event::listen(MigrationsStarted::class, function () use (&$calls) {
        if (++$calls === 1) {
            throw new LostConnectionException('Lost connection and no reconnector available.');
        }
    });

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('starting over')
        ->doesntExpectOutputToContain('Migration failed')
        ->assertExitCode(0);

    expect(Schema::hasTable('wait_one'))->toBeTrue();
});

it('starts over when the connection is lost while it looks for what a restore left', function () {
    $swap = new class(config('database.connections.pgsql')) extends DatabaseSwap
    {
        public int $asked = 0;

        public function leftovers(): array
        {
            if (++$this->asked === 1) {
                throw new LostConnectionException('Lost connection and no reconnector available.');
            }

            return parent::leftovers();
        }
    };
    app()->instance(DatabaseSwap::class, $swap);

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('starting over')
        ->expectsOutputToContain('Nothing to migrate')
        ->assertExitCode(0);

    expect($swap->asked)->toBe(2);
});

/** Loses the connection at a statement that records the state, when $when says so. */
function loseRecording(Closure $when): void
{
    DB::listen(function (QueryExecuted $query) use ($when) {
        if (str_starts_with($query->sql, 'insert into tesserarr_schema_state') && $when()) {
            throw new LostConnectionException('Lost connection and no reconnector available.');
        }
    });
}

it('starts over when the connection is lost while the state is recorded before a migration', function () {
    $times = 0;
    loseRecording(function () use (&$times) {
        return ++$times === 1;
    });

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('starting over')
        ->expectsOutputToContain('Nothing to migrate')
        ->assertExitCode(0);
});

it('does not start over when the state cannot be recorded after the migrations', function () {
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one');
    $dumper = countingDumper(fn (int $call, string $path) => file_put_contents($path, 'dump'));
    loseRecording(fn () => Schema::hasTable('wait_one'));

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('The state of the database could not be recorded')
        ->doesntExpectOutputToContain('starting over')
        ->assertExitCode(1);

    expect($dumper->calls)->toBe(1);
});

it('does not try again when anything loses the connection after the migrations', function () {
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one');
    $dumper = countingDumper(fn (int $call, string $path) => file_put_contents($path, 'dump'));
    Log::listen(function (MessageLogged $logged) {
        if ($logged->message === 'migrate.done') {
            throw new LostConnectionException('Lost connection and no reconnector available.');
        }
    });

    expect(fn () => $this->artisan('tesserarr:migrate')->run())->toThrow(LostConnectionException::class)
        ->and($dumper->calls)->toBe(1);
});

/** @return list<string> the names of the finished backups, oldest first */
function backupsIn(string $dir): array
{
    return array_map(basename(...), glob("{$dir}/pre-migrate-*.dump") ?: []);
}

/** @return list<string> */
function olderBackups(string $dir): array
{
    File::ensureDirectoryExists($dir);
    foreach (range(1, 4) as $n) {
        file_put_contents("{$dir}/pre-migrate-20260101T00000{$n}.000000Z-0000000{$n}-1.0.0.dump", 'old');
    }

    return backupsIn($dir);
}

/** A dumper that writes "dump <n>" and counts its calls. */
function numberedDumper(): object
{
    return countingDumper(fn (int $call, string $path) => file_put_contents($path, "dump {$call}"));
}

it('keeps every older backup over three attempts and leaves one of this run', function (bool $thirdSucceeds) {
    $older = olderBackups($this->backupDir);
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one');
    $dumper = numberedDumper();
    // The lock goes after each finished backup, before the migration starts.
    flickeringLock($thirdSucceeds ? fn (int $asked) => $asked === 3 || $asked === 6 : fn (int $asked) => $asked % 3 === 0);

    $this->artisan('tesserarr:migrate')->assertExitCode($thirdSucceeds ? 0 : 1);

    $names = backupsIn($this->backupDir);
    expect($dumper->calls)->toBe(3)
        ->and($names)->toHaveCount(5)
        ->and(array_slice($names, 0, 4))->toBe($older)
        ->and(file_get_contents($this->backupDir.'/'.$names[4]))->toBe('dump 3');
})->with(['the third attempt migrates' => true, 'all three lose the lock' => false]);

it('keeps the older backups and writes none when the lock goes during every dump', function () {
    $older = olderBackups($this->backupDir);
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one');
    $dumper = countingDumper(function (int $call, string $path) {
        file_put_contents($path, 'dump');
        endLockSession();
    });

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('lost 3 times; nothing was migrated')
        ->doesntExpectOutputToContain('Backup written')
        ->assertExitCode(1);

    expect($dumper->calls)->toBe(3)
        ->and(backupsIn($this->backupDir))->toBe($older)
        ->and(glob($this->backupDir.'/*.partial') ?: [])->toBe([]);
});

it('leaves the unfinished dump of another run alone once the lock is gone', function () {
    File::ensureDirectoryExists($this->backupDir);
    $theirs = $this->backupDir.'/pre-migrate-20260101T000000.000000Z-0a1b2c3d-1.0.0.dump.partial';
    file_put_contents($theirs, 'in progress');
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one');
    $dumper = numberedDumper();
    flickeringLock(fn (int $asked) => true);

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('lost 3 times; nothing was migrated')
        ->assertExitCode(1);

    expect(is_file($theirs))->toBeTrue()
        ->and(file_get_contents($theirs))->toBe('in progress')
        ->and($dumper->calls)->toBe(0);
});

it('keeps the clean backup when the lock goes during a later dump and another run migrates', function () {
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one');
    $dumper = numberedDumper();
    flickeringLock(function (int $asked) {
        // Attempt 1 loses the lock after its backup, attempt 2 during its
        // dump, while another run migrates part of the way.
        if ($asked === 5) {
            DB::table('migrations')->insert(['migration' => '2099_01_00_000000_elsewhere', 'batch' => 99]);
        }

        return $asked === 3 || $asked === 5;
    });

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    $contents = array_map(
        fn (string $name) => (str_contains($name, '-mid-upgrade') ? 'half: ' : 'complete: ').file_get_contents($this->backupDir.'/'.$name),
        backupsIn($this->backupDir),
    );
    expect($dumper->calls)->toBe(3)
        ->and($contents)->toBe(['complete: dump 1', 'half: dump 3']);
});

it('keeps the backup of an earlier attempt when the database has moved on since', function () {
    waitMigration($this->migrationDir, '2099_01_01_000000_wait_one', 'wait_one');
    numberedDumper();
    flickeringLock(function (int $asked) {
        if ($asked !== 3) {
            return false;
        }
        // Another release migrated part of the way while the lock was gone.
        DB::table('migrations')->insert(['migration' => '2099_01_00_000000_elsewhere', 'batch' => 99]);

        return true;
    });

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    $names = backupsIn($this->backupDir);
    expect($names)->toHaveCount(2)
        ->and($names[0])->not->toContain('-mid-upgrade')
        ->and($names[1])->toContain('-mid-upgrade');
});

it('waits before a restore command touches the server', function () {
    behindGate($this, 'refuse:1200,forward');

    $this->artisan('tesserarr:restore', ['--remove-leftovers' => true])
        ->expectsOutputToContain('Waiting for the database: it refuses connections.')
        ->assertExitCode(0);
});

it('refuses a restore at once on a wrong password and prints no credentials', function () {
    serverRefusingLogin();

    $this->artisan('tesserarr:restore', ['--remove-leftovers' => true])
        ->expectsOutputToContain('The database cannot be used: the password was not accepted. Nothing was changed.')
        ->doesntExpectOutputToContain('zz_nobody')
        ->assertExitCode(1);
});

it('waits for the database at the start of the web process', function () {
    behindGate($this, 'refuse:1200,forward');

    $this->artisan('tesserarr:start')
        ->expectsOutputToContain('Waiting for the database: it refuses connections.')
        ->assertExitCode(0);
});

it('does not start over the web start when the password is wrong', function () {
    serverRefusingLogin();

    $this->artisan('tesserarr:start')
        ->expectsOutputToContain('The database cannot be used: the password was not accepted.')
        ->assertExitCode(1);
});
