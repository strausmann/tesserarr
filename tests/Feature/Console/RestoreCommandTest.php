<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Database\Backup\DatabaseRestorer;
use App\Database\Backup\DatabaseSwap;
use App\Database\Backup\RestoreFailed;
use App\Database\PostgresMigrationLock;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;

// tesserarr:restore: a backup goes into a NEW database; the database in use is
// only renamed after that worked, and never dropped. pg_restore is replaced
// here (scripts/smoke/migrate.sh runs the real one); the databases are real
// PostgreSQL databases.

final class FakeRestorer implements DatabaseRestorer
{
    /** @var list<string> */
    public array $restoredInto = [];

    public ?string $verifyFails = null;

    public ?string $restoreFails = null;

    /** @var list<string> */
    public array $errorLines = [];

    /** Runs while the backup is loading. */
    public ?Closure $during = null;

    public function verify(string $path): void
    {
        if ($this->verifyFails !== null) {
            throw new RestoreFailed($this->verifyFails);
        }
    }

    public function restore(string $path, string $database): void
    {
        if ($this->restoreFails !== null) {
            throw new RestoreFailed($this->restoreFails, $this->errorLines);
        }
        $this->restoredInto[] = $database;
        if ($this->during !== null) {
            ($this->during)();
        }
        databasePdo($database)->exec('create table from_backup (content text)');
        databasePdo($database)->exec("insert into from_backup values ('".str_replace("'", '', (string) file_get_contents($path))."')");
    }
}

function databasePdo(string $database): PDO
{
    $config = config('database.connections.pgsql');

    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $database),
        (string) $config['username'],
        (string) $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

/** A closed connection leaves pg_stat_activity a moment later; the command counts it. */
function waitUntilUnused(string $database): void
{
    $query = databasePdo('postgres')->prepare('select count(*) from pg_stat_activity where datname = ?');
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $query->execute([$database]);
        if ((int) $query->fetchColumn() === 0) {
            return;
        }
        usleep(50_000);
    }
    throw new RuntimeException('the database is still in use');
}

/** @return list<string> the databases whose name starts with $prefix */
function databasesStarting(string $prefix): array
{
    $query = databasePdo('postgres')->prepare('select datname from pg_database where datname like ? order by datname');
    $query->execute([$prefix.'%']);

    return $query->fetchAll(PDO::FETCH_COLUMN);
}

function hasTableIn(string $database, string $table): bool
{
    return databasePdo($database)->query("select to_regclass('public.{$table}') is not null")->fetchColumn() === true;
}

const DUMP_NAME = 'pre-migrate-20261201T101500.000001Z-aaaaaaaa-0.1.0.dump';

beforeEach(function () {
    $this->backupDir = sys_get_temp_dir().'/tesserarr-restore-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->backupDir);
    config(['tesserarr.backup.dir' => $this->backupDir]);
    file_put_contents($this->backupDir.'/'.DUMP_NAME, 'state-before');

    $this->live = 'restore_test_'.bin2hex(random_bytes(4));
    databasePdo('postgres')->exec("create database {$this->live} template template0");
    databasePdo($this->live)->exec('create table in_use (id int)');
    waitUntilUnused($this->live);
    app()->bind(DatabaseSwap::class, fn () => new DatabaseSwap(['database' => $this->live] + config('database.connections.pgsql')));

    $this->restorer = new FakeRestorer;
    app()->instance(DatabaseRestorer::class, $this->restorer);

    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) {
        $this->logged[] = $event->message.' '.json_encode($event->context);
    });
});

afterEach(function () {
    foreach (databasesStarting($this->live) as $name) {
        databasePdo('postgres')->exec("drop database {$name} with (force)");
    }
    File::deleteDirectory($this->backupDir);
});

it('restores into a new database and keeps the old one under another name', function () {
    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])
        ->expectsOutputToContain('Restored')
        ->assertExitCode(0);

    $databases = databasesStarting($this->live);
    expect($databases)->toHaveCount(2)
        ->and($databases[1])->toStartWith($this->live.'_before_')
        ->and(hasTableIn($this->live, 'from_backup'))->toBeTrue()
        ->and(hasTableIn($this->live, 'in_use'))->toBeFalse()
        ->and(hasTableIn($databases[1], 'in_use'))->toBeTrue()
        ->and(implode("\n", $this->logged))->toContain('restore.done');
});

it('restores a database that is named by its path in the backup folder', function () {
    $this->artisan('tesserarr:restore', ['file' => $this->backupDir.'/'.DUMP_NAME])->assertExitCode(0);

    expect(hasTableIn($this->live, 'from_backup'))->toBeTrue();
});

it('writes an audit entry of the console after a restore', function () {
    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])->assertExitCode(0);

    $entry = AuditEntry::query()->where('action', 'database.restore')->sole();
    expect($entry->actor_type)->toBe('cli')->and($entry->context['backup'])->toBe(DUMP_NAME);
});

it('changes nothing for a name that is no backup in the folder', function (string $file) {
    file_put_contents($this->backupDir.'/notes.txt', 'x');
    file_put_contents($this->backupDir.'/pre-migrate-20261202T000000.000000Z-bbbbbbbb-0.1.0.dump', '');
    file_put_contents(dirname($this->backupDir).'/'.DUMP_NAME, 'outside');
    symlink($this->backupDir.'/'.DUMP_NAME, $this->backupDir.'/pre-migrate-20261203T000000.000000Z-cccccccc-0.1.0.dump');

    try {
        $this->artisan('tesserarr:restore', ['file' => $file])
            ->expectsOutputToContain('Nothing was changed')
            ->assertExitCode(1);
    } finally {
        @unlink(dirname($this->backupDir).'/'.DUMP_NAME);
    }

    expect(databasesStarting($this->live))->toBe([$this->live])
        ->and(hasTableIn($this->live, 'in_use'))->toBeTrue()
        ->and($this->restorer->restoredInto)->toBe([]);
})->with([
    'a typo' => ['pre-migrate-20261201T101500.000001Z-aaaaaaaa-0.1.0.dmp'],
    'a placeholder' => ['<file>'],
    'no backup name' => ['notes.txt'],
    'an empty file' => ['pre-migrate-20261202T000000.000000Z-bbbbbbbb-0.1.0.dump'],
    'another folder' => ['/tmp/'.DUMP_NAME],
    'a parent folder' => ['../'.DUMP_NAME],
    'a symlink' => ['pre-migrate-20261203T000000.000000Z-cccccccc-0.1.0.dump'],
]);

it('changes nothing when pg_restore cannot read the file', function () {
    $this->restorer->verifyFails = 'pg_restore exited with code 1';

    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])
        ->expectsOutputToContain('Nothing was changed')
        ->assertExitCode(1);

    expect(databasesStarting($this->live))->toBe([$this->live])->and(hasTableIn($this->live, 'in_use'))->toBeTrue();
});

it('drops the new database and keeps the old one when the restore fails', function (string $reason) {
    $this->restorer->restoreFails = $reason;

    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])
        ->expectsOutputToContain($reason)
        ->assertExitCode(1);

    expect(databasesStarting($this->live))->toBe([$this->live])
        ->and(hasTableIn($this->live, 'in_use'))->toBeTrue()
        ->and(implode("\n", $this->logged))->toContain('restore.failed');
})->with(['pg_restore exited with code 1', 'pg_restore timed out after 3600 s', 'pg_restore could not be run']);

it('shows what pg_restore said, the state of the system and what to do next', function () {
    $this->restorer->restoreFails = 'pg_restore exited with code 1';
    $this->restorer->errorLines = ['pg_restore: error: COPY failed for table "users"'];

    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])
        ->expectsOutputToContain('pg_restore: error: COPY failed for table "users"')
        ->expectsOutputToContain('The database in use is unchanged')
        ->expectsOutputToContain('run tesserarr:restore again')
        ->assertExitCode(1);

    expect(implode("\n", $this->logged))->not->toContain('COPY failed');
});

/** Whether the server accepts new sessions on the database. */
function acceptsConnections(string $database): bool
{
    return databasePdo('postgres')->query("select datallowconn from pg_database where datname = '{$database}'")->fetchColumn() === true;
}

it('renames both databases or neither when the second rename fails', function () {
    app()->bind(DatabaseSwap::class, fn () => new class(['database' => $this->live] + config('database.connections.pgsql')) extends DatabaseSwap
    {
        private int $renames = 0;

        protected function rename(string $from, string $to): void
        {
            if (++$this->renames > 1) {
                throw new RuntimeException('rename refused');
            }
            parent::rename($from, $to);
        }
    });

    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])
        ->expectsOutputToContain('The database in use is unchanged')
        ->assertExitCode(1);

    expect(databasesStarting($this->live))->toBe([$this->live])
        ->and(hasTableIn($this->live, 'in_use'))->toBeTrue()
        ->and(acceptsConnections($this->live))->toBeTrue();
});

it('keeps both databases open after a restore', function () {
    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])->assertExitCode(0);

    foreach (databasesStarting($this->live) as $name) {
        expect(acceptsConnections($name))->toBeTrue();
    }
});

it('refuses while a migration holds the lock', function () {
    $holder = databasePdo('postgres');
    $holder->query('select pg_advisory_lock('.PostgresMigrationLock::KEY.", hashtext('{$this->live}'))");

    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])
        ->expectsOutputToContain('A tesserarr:migrate or another tesserarr:restore is running')
        ->assertExitCode(1);

    expect(databasesStarting($this->live))->toBe([$this->live])->and($this->restorer->restoredInto)->toBe([]);
});

it('holds the lock and accepts no session while the backup loads', function () {
    $seen = [];
    $this->restorer->during = function () use (&$seen) {
        $seen['migrate'] = Artisan::call('tesserarr:migrate', ['--lock-timeout' => 1]);
        $seen['log'] = implode("\n", $this->logged);
        try {
            databasePdo($this->live);
            $seen['session'] = 'opened';
        } catch (PDOException) {
            $seen['session'] = 'refused';
        }
    };

    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])->assertExitCode(0);

    expect($seen['migrate'])->toBe(1)
        ->and($seen['log'])->toContain('migrate.locked')
        ->and($seen['session'])->toBe('refused');
});

it('does not swap when a session shows up after the first check', function (int $call) {
    app()->bind(DatabaseSwap::class, fn () => new class(['database' => $this->live] + config('database.connections.pgsql'), $call) extends DatabaseSwap
    {
        private int $calls = 0;

        public function __construct(array $connection, private readonly int $from)
        {
            parent::__construct($connection);
        }

        public function connections(): int
        {
            return ++$this->calls >= $this->from ? 1 : parent::connections();
        }
    });

    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])
        ->expectsOutputToContain('the database is in use')
        ->assertExitCode(1);

    expect(databasesStarting($this->live))->toBe([$this->live])
        ->and(hasTableIn($this->live, 'in_use'))->toBeTrue()
        ->and(acceptsConnections($this->live))->toBeTrue();
})->with(['right after closing' => 2, 'right before the swap' => 3]);

it('reports the copies of interrupted restores and removes only those on request', function () {
    $left = $this->live.'_restore_20261201101500';
    $others = [$this->live.'_before_20261201101500', $this->live.'_restore_mine'];
    foreach ([$left, ...$others] as $name) {
        databasePdo('postgres')->exec("create database {$name} template template0");
    }

    $this->artisan('tesserarr:restore')
        ->expectsOutputToContain($left)
        ->expectsOutputToContain('--remove-leftovers')
        ->assertExitCode(0);
    expect(databasesStarting($this->live))->toContain($left);

    $this->artisan('tesserarr:restore', ['--remove-leftovers' => true])
        ->expectsOutputToContain('Removed '.$left)
        ->assertExitCode(0);

    expect(databasesStarting($this->live))->toEqualCanonicalizing([$this->live, ...$others]);
});

it('removes nothing while a restore or a migration runs, or with a file name', function () {
    $left = $this->live.'_restore_20261201101500';
    databasePdo('postgres')->exec("create database {$left} template template0");
    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME, '--remove-leftovers' => true])->assertExitCode(1);

    $holder = databasePdo('postgres');
    $holder->query('select pg_advisory_lock('.PostgresMigrationLock::KEY.", hashtext('{$this->live}'))");
    $this->artisan('tesserarr:restore', ['--remove-leftovers' => true])->assertExitCode(1);

    expect(databasesStarting($this->live))->toContain($left);
});

it('says what to do when the database is missing', function () {
    $kept = $this->live.'_before_20261201101500';
    databasePdo('postgres')->exec("alter database {$this->live} rename to {$kept}");

    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])
        ->expectsOutputToContain('There is no database called '.$this->live)
        ->expectsOutputToContain("alter database \"{$kept}\" rename to \"{$this->live}\"")
        ->assertExitCode(1);

    expect(databasesStarting($this->live))->toBe([$kept]);
});

it('recovers from a restore that was killed at any step', function (string $point, bool $open, bool $swapped) {
    $process = proc_open(
        [PHP_BINARY, base_path('tests/Fixtures/restore-and-die.php'), $point, $this->live, $this->backupDir, DUMP_NAME],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    while (($status = proc_get_status($process))['running']) {
        usleep(20_000);
    }
    expect($status['signaled'])->toBeTrue($output)->and($status['termsig'])->toBe(9);
    waitUntilServerForgot($this->live);

    // Never a state without a database of the expected name.
    $prefix = $this->live.'_before_';
    expect(databasesStarting($this->live))->toContain($this->live)
        ->and(array_filter(databasesStarting($this->live), fn (string $name) => str_starts_with($name, $prefix)))->toHaveCount($swapped ? 1 : 0)
        ->and(acceptsConnections($this->live))->toBe($open);

    // The next run opens the database again, names what is left over and finishes.
    $this->travel(2)->seconds();
    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])->assertExitCode(0);

    expect(hasTableIn($this->live, 'from_backup'))->toBeTrue()->and(acceptsConnections($this->live))->toBeTrue();
})->with([
    'after creating the new database' => ['create', true, false],
    'after closing the database' => ['close', false, false],
    'while the backup loads' => ['load', false, false],
    'between the two renames' => ['rename', false, false],
    'after the swap' => ['swapped', true, true],
]);

/** The killed process takes a moment to leave the server: its sessions, locks and open transaction. */
function waitUntilServerForgot(string $database): void
{
    $query = databasePdo('postgres')->prepare("select count(*) from pg_locks where locktype = 'advisory' and objid = (hashtext(?)::bigint & 4294967295)::oid");
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $query->execute([$database]);
        if ((int) $query->fetchColumn() === 0) {
            return;
        }
        usleep(50_000);
    }
    throw new RuntimeException('the killed restore still holds the lock');
}

it('refuses while another connection uses the database', function () {
    $open = databasePdo($this->live);

    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])
        ->expectsOutputToContain('Stop web, worker, scheduler and reverb')
        ->assertExitCode(1);
    $open = null;

    expect(databasesStarting($this->live))->toBe([$this->live])->and($this->restorer->restoredInto)->toBe([]);
});

it('lists the backups with their times, complete ones first', function () {
    file_put_contents($this->backupDir.'/pre-migrate-20261205T000000.000000Z-bbbbbbbb-0.2.0-mid-upgrade.dump', 'x');

    $this->artisan('tesserarr:restore')
        ->expectsTable(['Backup', 'Taken', 'State'], [
            [DUMP_NAME, '2026-12-01 10:15:00 UTC', 'complete'],
            ['pre-migrate-20261205T000000.000000Z-bbbbbbbb-0.2.0-mid-upgrade.dump', '2026-12-05 00:00:00 UTC', 'half-finished upgrade'],
        ])
        ->assertExitCode(0);

    expect(databasesStarting($this->live))->toBe([$this->live]);
});
