<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Database\Backup\BackupFailed;
use App\Database\Backup\CompleteState;
use App\Database\Backup\DatabaseDumper;
use App\Database\Backup\DatabaseSwap;
use App\Database\Backup\PreMigrateBackups;
use App\Database\MigrationLock;
use App\Database\PostgresMigrationLock;
use App\Models\User;
use App\Settings\SettingsRegistry;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

// tesserarr:migrate (CONTRIBUTING.md, "Set up your environment"): a backup
// before every migration that changes something, never a migration without it.
// The dumper is replaced here; the real pg_dump of the image is exercised by
// scripts/smoke/migrate.sh in the Docker job.

/**
 * A dumper that runs a callback instead of pg_dump.
 */
final class FakeDumper implements DatabaseDumper
{
    public int $calls = 0;

    /** @param  Closure(string): void  $write */
    public function __construct(private Closure $write) {}

    public function dump(string $path): void
    {
        $this->calls++;
        ($this->write)($path);
    }
}

/** A connection to the server's maintenance database. */
function maintenancePdo(): PDO
{
    $config = config('database.connections.pgsql');

    return new PDO(sprintf('pgsql:host=%s;port=%s;dbname=postgres', $config['host'], $config['port']), (string) $config['username'], (string) $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

beforeEach(function () {
    $this->backupDir = sys_get_temp_dir().'/tesserarr-backups-'.bin2hex(random_bytes(6));
    $this->migrationDir = sys_get_temp_dir().'/tesserarr-migrations-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->migrationDir);
    config(['tesserarr.backup.dir' => $this->backupDir, 'app.version' => '0.1.0-rc.1']);

    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) {
        $this->logged[] = $event->message.' '.json_encode($event->context);
    });
});

afterEach(function () {
    File::deleteDirectory($this->backupDir);
    File::deleteDirectory($this->migrationDir);
});

function useDumper(Closure $write): FakeDumper
{
    $dumper = new FakeDumper($write);
    app()->instance(DatabaseDumper::class, $dumper);

    return $dumper;
}

/**
 * Registers a pending migration that creates the table t4_probe.
 */
function pendingProbeMigration(string $dir): void
{
    file_put_contents($dir.'/2099_01_01_000000_create_t4_probe_table.php', <<<'PHP'
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration
        {
            public function up(): void
            {
                Schema::create('t4_probe', function (Blueprint $table) {
                    $table->id();
                });
            }
        };
        PHP);
    app('migrator')->path($dir);
}

/** @return list<string> */
function dumpNames(string $dir): array
{
    $names = array_map('basename', glob($dir.'/pre-migrate-*.dump') ?: []);
    sort($names);

    return $names;
}

it('skips the backup when nothing is pending', function () {
    $dumper = useDumper(fn (string $path) => file_put_contents($path, 'dump'));

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('Nothing to migrate')
        ->assertExitCode(0);

    expect($dumper->calls)->toBe(0)
        ->and(is_dir($this->backupDir) ? dumpNames($this->backupDir) : [])->toBe([]);
});

/**
 * Registers two migrations: the first creates t4_probe, the second fails.
 */
function halfFinishedUpgrade(string $dir): void
{
    pendingProbeMigration($dir);
    file_put_contents($dir.'/2099_01_02_000000_broken.php', <<<'PHP'
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Support\Facades\DB;

        return new class extends Migration
        {
            public function up(): void
            {
                DB::statement("select * from t4_missing_table");
            }
        };
        PHP);
}

/**
 * Runs tesserarr:migrate with a dumper that writes $content, and returns the
 * name of the backup it added, or null.
 */
function migrateOnce(object $test, int $exit, string $content = 'dump'): ?string
{
    $before = is_dir($test->backupDir) ? dumpNames($test->backupDir) : [];
    $test->travel(1)->seconds();
    useDumper(fn (string $path) => file_put_contents($path, $content));
    $test->artisan('tesserarr:migrate')->assertExitCode($exit);

    return array_values(array_diff(dumpNames($test->backupDir), $before))[0] ?? null;
}

/** A migration of the given name that fails before it changes anything. */
function brokenMigration(string $dir, string $name = '2099_02_01_000000_broken_again'): void
{
    file_put_contents("{$dir}/{$name}.php", "<?php\nreturn new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void { throw new RuntimeException('no'); } };\n");
    app('migrator')->path($dir);
}

function noopMigration(string $dir, string $name): void
{
    file_put_contents("{$dir}/{$name}.php", "<?php\nreturn new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void {} };\n");
    app('migrator')->path($dir);
}

it('marks every backup of a half finished upgrade and keeps the complete one', function () {
    config(['tesserarr.setting_env.TESSERARR_BACKUP_KEEP' => '1']);
    halfFinishedUpgrade($this->migrationDir);
    $complete = migrateOnce($this, 1, 'before the upgrade');

    foreach (range(1, 3) as $again) {
        expect(migrateOnce($this, 1, 'half migrated'))->toEndWith('-mid-upgrade.dump');
    }
    expect(dumpNames($this->backupDir))->toHaveCount(2)
        ->and(file_get_contents($this->backupDir.'/'.$complete))->toBe('before the upgrade');

    // The fixed release finishes the upgrade: the complete backup still stands.
    unlink($this->migrationDir.'/2099_01_02_000000_broken.php');
    noopMigration($this->migrationDir, '2099_01_03_000000_noop');
    expect(migrateOnce($this, 0))->toEndWith('-mid-upgrade.dump');
    expect(dumpNames($this->backupDir))->toHaveCount(2)->toContain($complete);

    // And the next upgrade starts clean again.
    noopMigration($this->migrationDir, '2099_01_04_000000_noop');
    expect(migrateOnce($this, 0))->not->toContain('mid-upgrade');
});

it('takes a complete backup again when the failed run applied nothing', function () {
    brokenMigration($this->migrationDir);

    expect(migrateOnce($this, 1))->not->toContain('mid-upgrade')
        ->and(migrateOnce($this, 1))->not->toContain('mid-upgrade')
        ->and(migrateOnce($this, 1))->not->toContain('mid-upgrade');
});

it('takes the state of the previous version as complete once it found nothing to migrate', function () {
    halfFinishedUpgrade($this->migrationDir);
    migrateOnce($this, 1);
    // The previous image: it does not know the migrations of the new one.
    File::cleanDirectory($this->migrationDir);
    expect(migrateOnce($this, 0))->toBeNull();

    // Weeks of operation later, the next upgrade fails twice.
    $this->travel(30)->days();
    brokenMigration($this->migrationDir);

    expect(migrateOnce($this, 1, 'weeks of work'))->not->toContain('mid-upgrade')
        ->and(migrateOnce($this, 1, 'weeks of work'))->not->toContain('mid-upgrade');
});

it('stays half finished when the backup from before the upgrade is deleted', function () {
    halfFinishedUpgrade($this->migrationDir);
    $complete = migrateOnce($this, 1);
    unlink($this->backupDir.'/'.$complete);

    expect(migrateOnce($this, 1))->toEndWith('-mid-upgrade.dump')
        ->and(migrateOnce($this, 1))->toEndWith('-mid-upgrade.dump');

    // Nothing complete is left: no way back is suggested.
    useDumper(fn (string $path) => file_put_contents($path, 'half'));
    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('There is no complete backup')
        ->doesntExpectOutputToContain('To go back:')
        ->assertExitCode(1);
});

it('lists what there is to go back to, complete ones first, with their times', function () {
    $this->travelTo(Carbon::parse('2026-11-24 12:00:00', 'UTC'));
    halfFinishedUpgrade($this->migrationDir);
    $complete = migrateOnce($this, 1);
    $this->travel(1)->hours();
    useDumper(fn (string $path) => file_put_contents($path, 'half'));

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('this backup is not a complete state')
        ->expectsOutputToContain('Backups, complete ones first:')
        ->expectsOutputToContain($complete.'  taken 2026-11-24 12:00:01 UTC  complete')
        ->expectsOutputToContain('13:00:01 UTC  half-finished upgrade')
        ->expectsOutputToContain('Everything entered after the time that backup was taken is missing then.')
        ->assertExitCode(1);
});

it('records the state in the database, before the first migration runs', function () {
    halfFinishedUpgrade($this->migrationDir);
    $ran = app('migrator')->getRepository()->getRan();
    $atDumpTime = null;
    useDumper(function (string $path) use (&$atDumpTime) {
        $atDumpTime = (new CompleteState)->recorded();
        file_put_contents($path, 'dump');
    });

    $this->artisan('tesserarr:migrate')->assertExitCode(1);

    expect($atDumpTime)->toEqualCanonicalizing($ran)
        ->and((new CompleteState)->recorded())->toEqualCanonicalizing($ran);
});

it('records what has run after a successful upgrade and when nothing was pending', function () {
    expect((new CompleteState)->recorded())->toBeNull();
    migrateOnce($this, 0);
    expect((new CompleteState)->recorded())->toEqualCanonicalizing(app('migrator')->getRepository()->getRan());

    pendingProbeMigration($this->migrationDir);
    migrateOnce($this, 0);
    expect((new CompleteState)->recorded())->toContain('2099_01_01_000000_create_t4_probe_table');
});

it('writes the audit entry once when only recording the state failed', function () {
    migrateOnce($this, 0);
    $entries = fn (): int => AuditEntry::query()->where('action', AuditAction::DatabaseMigrated->value)->count();
    $before = $entries();
    file_put_contents($this->migrationDir.'/2099_01_01_000000_refuse_the_state.php', "<?php\nreturn new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void { Illuminate\\Support\\Facades\\DB::statement('alter table tesserarr_schema_state add constraint refuse_record check (id <> 1) not valid'); } };\n");
    app('migrator')->path($this->migrationDir);

    migrateOnce($this, 1);
    expect($entries())->toBe($before + 1);

    DB::statement('alter table tesserarr_schema_state drop constraint refuse_record');
    migrateOnce($this, 0);
    expect($entries())->toBe($before + 1)
        ->and((new CompleteState)->recorded())->toContain('2099_01_01_000000_refuse_the_state');
});

it('migrates an empty database without a backup', function () {
    $live = 'migrate_test_'.bin2hex(random_bytes(4));
    maintenancePdo()->exec("create database {$live} template template0");

    try {
        // A process of its own: the test database is not empty, and there is no pg_dump here to call.
        $process = proc_open(
            [PHP_BINARY, base_path('artisan'), 'tesserarr:migrate'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['DB_DATABASE' => $live, 'TESSERARR_BACKUP_DIR' => $this->backupDir] + getenv(),
        );
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

        expect(proc_close($process))->toBe(0, $output)
            ->and($output)->toContain('The database is empty; no backup needed.')
            ->and(is_dir($this->backupDir) ? dumpNames($this->backupDir) : [])->toBe([]);
    } finally {
        maintenancePdo()->exec("drop database {$live} with (force)");
    }
});

it('opens a database that an interrupted restore left closed, and names its leftovers', function () {
    $live = 'migrate_test_'.bin2hex(random_bytes(4));
    $server = maintenancePdo();
    $server->exec("create database {$live} template template0");
    $server->exec("create database {$live}_restore_20261201101500 template template0");
    $server->exec("alter database {$live} allow_connections false");
    app()->bind(DatabaseSwap::class, fn () => new DatabaseSwap(['database' => $live] + config('database.connections.pgsql')));

    try {
        $this->artisan('tesserarr:migrate')
            ->expectsOutputToContain('left the database closed')
            ->expectsOutputToContain($live.'_restore_20261201101500')
            ->assertExitCode(0);

        expect($server->query("select datallowconn from pg_database where datname = '{$live}'")->fetchColumn())->toBeTrue();
    } finally {
        $server->exec("drop database {$live} with (force)");
        $server->exec("drop database {$live}_restore_20261201101500");
    }
});

it('says what to do when the database is missing, and migrates nothing', function () {
    $live = 'migrate_test_'.bin2hex(random_bytes(4));
    $server = maintenancePdo();
    $server->exec("create database {$live}_before_20261201101500 template template0");
    app()->bind(DatabaseSwap::class, fn () => new DatabaseSwap(['database' => $live] + config('database.connections.pgsql')));
    pendingProbeMigration($this->migrationDir);
    $dumper = useDumper(fn (string $path) => file_put_contents($path, 'dump'));

    try {
        $this->artisan('tesserarr:migrate')
            ->expectsOutputToContain('There is no database called '.$live)
            ->expectsOutputToContain("alter database \"{$live}_before_20261201101500\" rename to \"{$live}\"")
            ->assertExitCode(1);
    } finally {
        $server->exec("drop database {$live}_before_20261201101500");
    }

    expect($dumper->calls)->toBe(0)->and(Schema::hasTable('t4_probe'))->toBeFalse();
});

it('writes a non-empty 0600 dump before migrating', function () {
    pendingProbeMigration($this->migrationDir);
    $tableAtDumpTime = null;
    useDumper(function (string $path) use (&$tableAtDumpTime) {
        $tableAtDumpTime = Schema::hasTable('t4_probe');
        file_put_contents($path, 'PGDMP custom format');
    });

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    $names = dumpNames($this->backupDir);
    expect($tableAtDumpTime)->toBeFalse()
        ->and(Schema::hasTable('t4_probe'))->toBeTrue()
        ->and($names)->toHaveCount(1)
        ->and($names[0])->toMatch('/^pre-migrate-\d{8}T\d{6}\.\d{6}Z-[0-9a-f]{8}-0\.1\.0-rc\.1\.dump$/');

    $file = $this->backupDir.'/'.$names[0];
    clearstatcache();
    expect(filesize($file))->toBeGreaterThan(0)
        ->and(fileperms($file) & 0777)->toBe(0600);
});

it('does not migrate when the dump fails', function () {
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => throw new BackupFailed('pg_dump exited with code 1'));

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('Backup failed, nothing was migrated')
        ->assertExitCode(1);

    expect(Schema::hasTable('t4_probe'))->toBeFalse()
        ->and(DB::table('migrations')->where('migration', '2099_01_01_000000_create_t4_probe_table')->exists())->toBeFalse();
});

it('does not migrate when the dump is empty', function () {
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => touch($path));

    $this->artisan('tesserarr:migrate')->assertExitCode(1);

    expect(Schema::hasTable('t4_probe'))->toBeFalse()
        ->and(dumpNames($this->backupDir))->toBe([]);
});

it('keeps the five newest dumps', function () {
    File::ensureDirectoryExists($this->backupDir);
    $old = [];
    foreach (range(1, 6) as $day) {
        $name = sprintf('pre-migrate-202601%02dT000000.000000Z-0000000%d-0.0.%d.dump', $day, $day, $day);
        file_put_contents($this->backupDir.'/'.$name, 'old');
        $old[] = $name;
    }
    file_put_contents($this->backupDir.'/notes.txt', 'not a backup');
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => file_put_contents($path, 'new'));

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    $names = dumpNames($this->backupDir);
    expect($names)->toHaveCount(5)
        ->and($names)->not->toContain($old[0])
        ->and($names)->not->toContain($old[1])
        ->and(array_slice($names, 0, 4))->toBe(array_slice($old, 2))
        ->and(file_exists($this->backupDir.'/notes.txt'))->toBeTrue();
});

it('never logs table contents', function () {
    $marker = 'T4-ROW-'.bin2hex(random_bytes(4));
    User::factory()->create(['display_name' => $marker]);
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => file_put_contents($path, "COPY users FROM stdin;\n{$marker}\n"));

    $this->artisan('tesserarr:migrate')
        ->doesntExpectOutputToContain($marker)
        ->assertExitCode(0);

    $log = implode("\n", $this->logged);
    $name = dumpNames($this->backupDir)[0];
    expect($log)->not->toContain($marker)
        ->and($log)->toContain($name)
        ->and($log)->toContain('"origin":"cli"')
        ->and($log)->toContain('"bytes":'.filesize($this->backupDir.'/'.$name));
});

it('does not dump or migrate while another run holds the lock', function () {
    pendingProbeMigration($this->migrationDir);
    $dumper = useDumper(fn (string $path) => file_put_contents($path, 'dump'));
    $other = DB::connection('pgsql')->getPdo();
    $holder = new PDO($other->getAttribute(PDO::ATTR_DRIVER_NAME).':host='.config('database.connections.pgsql.host')
        .';port='.config('database.connections.pgsql.port').';dbname=postgres',
        (string) config('database.connections.pgsql.username'), (string) config('database.connections.pgsql.password'));
    $holder->query('select pg_advisory_lock('.PostgresMigrationLock::KEY.", hashtext('".config('database.connections.pgsql.database')."'))");

    try {
        $this->artisan('tesserarr:migrate', ['--lock-timeout' => 1])
            ->expectsOutputToContain('Another tesserarr:migrate or tesserarr:restore is running')
            ->assertExitCode(1);
    } finally {
        $holder->query('select pg_advisory_unlock('.PostgresMigrationLock::KEY.", hashtext('".config('database.connections.pgsql.database')."'))");
    }

    expect($dumper->calls)->toBe(0)
        ->and(Schema::hasTable('t4_probe'))->toBeFalse();
});

it('fails with exit 1, keeps the backup and logs no sql when a migration fails', function () {
    file_put_contents($this->migrationDir.'/2099_01_01_000001_broken.php', <<<'PHP'
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Support\Facades\DB;

        return new class extends Migration
        {
            public function up(): void
            {
                DB::statement("select * from t4_missing_table where note = 'T4-SQL-MARKER'");
            }
        };
        PHP);
    app('migrator')->path($this->migrationDir);
    useDumper(fn (string $path) => file_put_contents($path, 'dump'));

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('Migration failed')
        ->doesntExpectOutputToContain('T4-SQL-MARKER')
        ->assertExitCode(1);

    $log = implode("\n", $this->logged);
    expect(dumpNames($this->backupDir))->toHaveCount(1)
        ->and($log)->toContain('migrate.failed')
        ->and($log)->toContain('"error":"Illuminate\\\\Database\\\\QueryException"')
        ->and($log)->not->toContain('T4-SQL-MARKER')
        ->and($log)->not->toContain('t4_missing_table');
});

it('removes a partial backup and logs the failure when the dumper aborts', function () {
    pendingProbeMigration($this->migrationDir);
    useDumper(function (string $path) {
        file_put_contents($path, 'half a dump');
        throw new RuntimeException('killed');
    });

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('Backup failed, nothing was migrated')
        ->assertExitCode(1);

    expect(Schema::hasTable('t4_probe'))->toBeFalse()
        ->and(array_values(array_diff(scandir($this->backupDir) ?: [], ['.', '..'])))->toBe([])
        ->and(implode("\n", $this->logged))->toContain('migrate.backup_failed');
});

it('keeps the older good backups after aborted runs', function () {
    File::ensureDirectoryExists($this->backupDir);
    $good = [];
    foreach (range(1, 5) as $day) {
        $name = sprintf('pre-migrate-202601%02dT000000.000000Z-0000000%d-0.0.%d.dump', $day, $day, $day);
        file_put_contents($this->backupDir.'/'.$name, 'good');
        $good[] = $name;
    }
    pendingProbeMigration($this->migrationDir);

    foreach (range(1, 3) as $attempt) {
        $this->travel(1)->seconds();
        useDumper(function (string $path) {
            file_put_contents($path, 'half a dump');
            throw new RuntimeException('timed out');
        });
        $this->artisan('tesserarr:migrate')->assertExitCode(1);
    }
    $this->travel(1)->seconds();
    useDumper(fn (string $path) => file_put_contents($path, 'complete'));
    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    $names = dumpNames($this->backupDir);
    expect($names)->toHaveCount(5)
        ->and(array_slice($names, 0, 4))->toBe(array_slice($good, 1))
        ->and(file_get_contents($this->backupDir.'/'.$names[4]))->toBe('complete')
        ->and(glob($this->backupDir.'/*.partial') ?: [])->toBe([]);
});

it('reports the original failure when releasing the lock fails', function () {
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => throw new BackupFailed('pg_dump exited with code 1'));
    app()->instance(MigrationLock::class, new class implements MigrationLock
    {
        public function acquire(int $timeoutSeconds): bool
        {
            return true;
        }

        public function held(): bool
        {
            return true;
        }

        public function release(): void
        {
            throw new RuntimeException('connection lost');
        }
    });

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('Backup failed, nothing was migrated')
        ->assertExitCode(1);

    $log = implode("\n", $this->logged);
    expect($log)->toContain('migrate.backup_failed')
        ->and($log)->toContain('migrate.unlock_failed')
        ->and($log)->toContain('"error":"RuntimeException"');
});

it('keeps five backups unless the setting says otherwise', function () {
    expect(app(SettingsRegistry::class)->backupKeep())->toBe(5);
});

it('keeps the number of backups the setting backups.keep says', function () {
    app(SettingsRegistry::class)->update(['backups_keep' => 2], Actor::cli('ops'));
    File::ensureDirectoryExists($this->backupDir);
    foreach (range(1, 5) as $day) {
        file_put_contents($this->backupDir.sprintf('/pre-migrate-202601%02dT000000.000000Z-0000000%d-0.0.%d.dump', $day, $day, $day), 'old');
    }
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => file_put_contents($path, 'new'));

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    expect(dumpNames($this->backupDir))->toHaveCount(2);
});

it('lets TESSERARR_BACKUP_KEEP override the setting', function () {
    app(SettingsRegistry::class)->update(['backups_keep' => 2], Actor::cli('ops'));
    config(['tesserarr.setting_env.TESSERARR_BACKUP_KEEP' => '4']);
    File::ensureDirectoryExists($this->backupDir);
    foreach (range(1, 5) as $day) {
        file_put_contents($this->backupDir.sprintf('/pre-migrate-202601%02dT000000.000000Z-0000000%d-0.0.%d.dump', $day, $day, $day), 'old');
    }
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => file_put_contents($path, 'new'));

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    expect(dumpNames($this->backupDir))->toHaveCount(4);
});

it('keeps the configured number of backups, from 1 to 50', function (int $keep) {
    config(['tesserarr.setting_env.TESSERARR_BACKUP_KEEP' => $keep]);
    File::ensureDirectoryExists($this->backupDir);
    foreach (range(1, 9) as $day) {
        file_put_contents($this->backupDir.sprintf('/pre-migrate-202601%02dT000000.000000Z-0000000%d-0.0.%d.dump', $day, $day, $day), 'old');
    }
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => file_put_contents($path, 'new'));

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    expect(dumpNames($this->backupDir))->toHaveCount(min($keep, 10));
})->with([1, 2, 50]);

it('refuses an invalid number of backups to keep before doing anything', function (mixed $keep) {
    config(['tesserarr.setting_env.TESSERARR_BACKUP_KEEP' => $keep]);
    pendingProbeMigration($this->migrationDir);
    $dumper = useDumper(fn (string $path) => file_put_contents($path, 'dump'));

    $this->artisan('tesserarr:migrate')
        ->expectsOutputToContain('TESSERARR_BACKUP_KEEP must be a whole number from 1 to 50')
        ->assertExitCode(1);

    expect($dumper->calls)->toBe(0)
        ->and(Schema::hasTable('t4_probe'))->toBeFalse();
})->with([0, 51, -1, 'abc', '2.5']);

it('removes partial backups left by a killed run and logs their names', function () {
    File::ensureDirectoryExists($this->backupDir);
    $stale = 'pre-migrate-20261101T000000.000000Z-0a1b2c3d-0.0.0-dev.dump.partial';
    file_put_contents($this->backupDir.'/'.$stale, 'half a dump from a killed run');
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => file_put_contents($path, 'complete'));

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    $log = implode("\n", $this->logged);
    expect(file_exists($this->backupDir.'/'.$stale))->toBeFalse()
        ->and($log)->toContain('migrate.partials_removed')
        ->and($log)->toContain('"count":1')
        ->and($log)->toContain($stale)
        ->and($log)->not->toContain('half a dump from a killed run');
});

it('leaves files alone that only look like a partial backup', function (string $name) {
    File::ensureDirectoryExists($this->backupDir);
    file_put_contents($this->backupDir.'/'.$name, 'not ours');
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => file_put_contents($path, 'complete'));

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    expect(file_get_contents($this->backupDir.'/'.$name))->toBe('not ours');
})->with([
    'pre-migrate-20261101T000000.000000Z-0a1b2c3d-0.0.0-dev.partial',
    'pre-migrate-20261101-0.0.0-dev.dump.partial',
    'x-pre-migrate-20261101T000000.000000Z-0a1b2c3d-0.0.0-dev.dump.partial',
    'pre-migrate-20261101T000000.000000Z-0a1b2c3d-0.0.0-dev.dump.partial.bak',
]);

it('does not follow a symlink named like a partial backup', function () {
    File::ensureDirectoryExists($this->backupDir);
    $target = $this->migrationDir.'/precious.dump';
    file_put_contents($target, 'precious');
    $link = $this->backupDir.'/pre-migrate-20261101T000000.000000Z-0a1b2c3d-0.0.0-dev.dump.partial';
    symlink($target, $link);
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => file_put_contents($path, 'complete'));

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    expect(file_get_contents($target))->toBe('precious')
        ->and(is_link($link))->toBeTrue();
});

it('keeps the original exception when releasing the lock fails as well', function () {
    $migrator = Mockery::mock(Migrator::class);
    $migrator->shouldReceive('paths')->andReturn([]);
    $migrator->shouldReceive('getMigrationFiles')->andThrow(new RuntimeException('original failure'));
    app()->instance('migrator', $migrator);
    app()->instance(Migrator::class, $migrator);
    app()->instance(MigrationLock::class, new class implements MigrationLock
    {
        public function acquire(int $timeoutSeconds): bool
        {
            return true;
        }

        public function held(): bool
        {
            return true;
        }

        public function release(): void
        {
            throw new LogicException('connection lost');
        }
    });

    expect(fn () => $this->artisan('tesserarr:migrate')->run())
        ->toThrow(RuntimeException::class, 'original failure');
    expect(implode("\n", $this->logged))->toContain('migrate.unlock_failed')
        ->and(implode("\n", $this->logged))->toContain('"error":"LogicException"');
});

it('never overwrites a backup written in the same second', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-24 12:00:00.123456', 'UTC'));
    $backups = new PreMigrateBackups($this->backupDir);
    $first = $backups->write(new FakeDumper(fn (string $path) => file_put_contents($path, 'first')), '0.1.0');
    $second = $backups->write(new FakeDumper(fn (string $path) => file_put_contents($path, 'second')), '0.1.0');
    Carbon::setTestNow();

    expect(dumpNames($this->backupDir))->toHaveCount(2)
        ->and($first->name())->not->toBe($second->name())
        ->and(file_get_contents($first->path))->toBe('first')
        ->and(file_get_contents($second->path))->toBe('second');
});

it('deletes only its own files inside the backup directory', function (string $name) {
    File::ensureDirectoryExists($this->backupDir.'/sub');
    $inside = $this->backupDir.'/sub/pre-migrate-20260101T000000.000000Z-0a1b2c3d-0.0.1.dump';
    $outside = dirname($this->backupDir).'/pre-migrate-20260101T000000.000000Z-0a1b2c3d-0.0.1.dump';
    file_put_contents($inside, 'keep');
    file_put_contents($outside, 'keep');

    try {
        expect((new PreMigrateBackups($this->backupDir))->deleteOwnFile($name))->toBeFalse()
            ->and(file_exists($inside))->toBeTrue()
            ->and(file_exists($outside))->toBeTrue();
    } finally {
        @unlink($outside);
    }
})->with([
    '../pre-migrate-20260101T000000.000000Z-0a1b2c3d-0.0.1.dump',
    'sub/pre-migrate-20260101T000000.000000Z-0a1b2c3d-0.0.1.dump',
]);

it('rotates and cleans up when the backup directory is given with a trailing slash', function () {
    File::ensureDirectoryExists($this->backupDir);
    foreach (range(1, 3) as $day) {
        file_put_contents($this->backupDir.sprintf('/pre-migrate-202601%02dT000000.000000Z-0000000%d-0.0.%d.dump', $day, $day, $day), 'old');
    }
    $stale = $this->backupDir.'/pre-migrate-20261101T000000.000000Z-0a1b2c3d-0.0.0-dev.dump.partial';
    file_put_contents($stale, 'half');
    config(['tesserarr.backup.dir' => $this->backupDir.'/', 'tesserarr.setting_env.TESSERARR_BACKUP_KEEP' => '1']);
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => file_put_contents($path, 'new'));

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    $names = dumpNames($this->backupDir);
    expect($names)->toHaveCount(1)
        ->and(file_get_contents($this->backupDir.'/'.$names[0]))->toBe('new')
        ->and(file_exists($stale))->toBeFalse();
});

it('leaves foreign files alone on rotation and clean-up', function () {
    File::ensureDirectoryExists($this->backupDir);
    $foreign = [
        'notes.txt',
        'pre-migrate-20260101T000000Z-0.0.1.dump',
        'nightly-20260101T000000.000000Z-0a1b2c3d-0.0.1.dump',
        'pre-migrate-20260101T000000Z-0.0.1.dump.partial',
    ];
    foreach ($foreign as $name) {
        file_put_contents($this->backupDir.'/'.$name, 'foreign');
    }
    config(['tesserarr.setting_env.TESSERARR_BACKUP_KEEP' => '1']);
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => file_put_contents($path, 'new'));

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    foreach ($foreign as $name) {
        expect(file_get_contents($this->backupDir.'/'.$name))->toBe('foreign');
    }
    $backups = new PreMigrateBackups($this->backupDir);
    foreach ($foreign as $name) {
        expect($backups->deleteOwnFile($name))->toBeFalse();
    }
    expect(dumpNames($this->backupDir))->toHaveCount(2); // the old-format name matches the glob, it is foreign
});

it('writes an audit entry of the console after a migration', function () {
    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => file_put_contents($path, 'PGDMP custom format'));

    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    $entry = AuditEntry::query()->where('action', 'database.migrate')->sole();
    expect($entry->actor_type)->toBe('cli')
        ->and($entry->context['migrated'])->toBe(1)
        ->and($entry->context['backup'])->toStartWith('pre-migrate-');
});

it('writes no audit entry when nothing was migrated or the backup failed', function () {
    $this->artisan('tesserarr:migrate')->assertExitCode(0);

    pendingProbeMigration($this->migrationDir);
    useDumper(fn (string $path) => throw new BackupFailed('pg_dump exited with code 1'));
    $this->artisan('tesserarr:migrate')->assertExitCode(1);

    expect(AuditEntry::query()->where('action', 'database.migrate')->count())->toBe(0);
});
