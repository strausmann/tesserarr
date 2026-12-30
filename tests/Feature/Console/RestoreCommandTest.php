<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Database\Backup\DatabaseRestorer;
use App\Database\Backup\DatabaseSwap;
use App\Database\Backup\RestoreFailed;
use Illuminate\Log\Events\MessageLogged;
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

it('says where the data is when the databases could not be put back', function () {
    app()->bind(DatabaseSwap::class, fn () => new class(['database' => $this->live] + config('database.connections.pgsql')) extends DatabaseSwap
    {
        private int $renames = 0;

        public function rename(string $from, string $to): void
        {
            if (++$this->renames > 1) {
                throw new RuntimeException('rename refused');
            }
            parent::rename($from, $to);
        }
    });

    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])
        ->expectsOutputToContain('Rename it back before you start the application')
        ->doesntExpectOutputToContain('unchanged')
        ->assertExitCode(1);

    $names = databasesStarting($this->live);
    expect($names)->toHaveCount(2)
        ->and($names[0])->toStartWith($this->live.'_before_')
        ->and($names[1])->toStartWith($this->live.'_restore_');
});

it('refuses while another connection uses the database', function () {
    $open = databasePdo($this->live);

    $this->artisan('tesserarr:restore', ['file' => DUMP_NAME])
        ->expectsOutputToContain('Stop web, worker, scheduler and reverb')
        ->assertExitCode(1);
    $open = null;

    expect(databasesStarting($this->live))->toBe([$this->live])->and($this->restorer->restoredInto)->toBe([]);
});

it('lists the backups, newest first, and says which hold a half finished upgrade', function () {
    file_put_contents($this->backupDir.'/pre-migrate-20261205T000000.000000Z-bbbbbbbb-0.2.0-mid-upgrade.dump', 'x');

    $this->artisan('tesserarr:restore')
        ->expectsTable(['Backup', 'State'], [
            ['pre-migrate-20261205T000000.000000Z-bbbbbbbb-0.2.0-mid-upgrade.dump', 'half-finished upgrade'],
            [DUMP_NAME, 'complete, from before an upgrade'],
        ])
        ->assertExitCode(0);

    expect(databasesStarting($this->live))->toBe([$this->live]);
});
