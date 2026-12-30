<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Database\Backup\DatabaseRestorer;
use App\Database\Backup\DatabaseSwap;
use App\Database\Backup\RestoreFailed;
use App\Models\User;
use App\Satellites\Satellite;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

// What tesserarr:restore does between loading a backup and putting it in use
// (ADR-0034). Real databases with the real schema: "the backup" is a copy of
// the database at one moment, and the test changes the database in use after it.
// Helpers for whole databases: tests/Support/Databases.php.

const RECONCILE_DUMP = 'pre-migrate-20261201T101500.000001Z-bbbbbbbb-0.1.0.dump';

/** Loads "the backup": the database the test copied, in place of pg_restore. */
final class CopyRestorer implements DatabaseRestorer
{
    public function __construct(public string $snapshot) {}

    public function verify(string $path): void {}

    public function restore(string $path, string $database): void
    {
        databasePdo('postgres')->exec("drop database {$database}");
        databasePdo('postgres')->exec("create database {$database} template {$this->snapshot}");
    }
}

/** A migrated, empty database, made once per test process. */
function migratedTemplate(): string
{
    $name = 'rec_template_'.getmypid();
    if (databasesStarting($name) === []) {
        databasePdo('postgres')->exec("create database {$name} template template0");
        config(['database.connections.rec_template' => ['database' => $name] + config('database.connections.pgsql')]);
        Artisan::call('migrate', ['--database' => 'rec_template', '--force' => true]);
        DB::purge('rec_template');
        register_shutdown_function(static function (string $name, array $config): void {
            $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=postgres', $config['host'], $config['port']), $config['username'], $config['password']);
            $pdo->exec("drop database if exists {$name} with (force)");
        }, $name, config('database.connections.pgsql'));
        waitUntilUnused($name);
    }

    return $name;
}

/** Copies the database in use: the moment of the backup. */
function takeBackup(string $live, string $snapshot): void
{
    DB::purge('rec');
    waitUntilUnused($live);
    databasePdo('postgres')->exec("create database {$snapshot} template {$live}");
}

function account(string $username, bool $operator = false): User
{
    $factory = User::factory();

    return ($operator ? $factory->operator() : $factory)->create(['username' => $username]);
}

function satellite(string $name): Satellite
{
    $satellite = Satellite::query()->create(['name' => $name, 'capabilities' => [], 'roots' => [], 'active_job_ids' => [], 'finished_job_ids' => []]);
    $satellite->createToken('satellite', ['satellite.execute']);

    return $satellite;
}

function invite(array $with = []): int
{
    return (int) DB::table('invitations')->insertGetId($with + [
        'kind' => 'access',
        'token_hash' => hash('sha256', Str::random(40)),
        'created_by_actor' => json_encode(['type' => 'cli']),
        'expires_at' => now()->addDay(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function restoreOutput(array $with = []): string
{
    // The application is stopped: the server forgets this session a moment later.
    if (! isset($with['--dry-run'])) {
        $database = (string) config('database.connections.rec.database');
        DB::purge('rec');
        waitUntilUnused($database);
    }
    $code = Artisan::call('tesserarr:restore', $with + ['file' => RECONCILE_DUMP]);
    $output = Artisan::output();
    expect($code)->toBe(0, $output);

    return $output;
}

beforeEach(function () {
    $this->backupDir = sys_get_temp_dir().'/tesserarr-reconcile-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->backupDir);
    config(['tesserarr.backup.dir' => $this->backupDir, 'session.table' => 'sessions']);
    file_put_contents($this->backupDir.'/'.RECONCILE_DUMP, 'x');

    $template = migratedTemplate();
    $this->live = 'rec_'.bin2hex(random_bytes(4));
    $this->snapshot = $this->live.'_snapshot';
    databasePdo('postgres')->exec("create database {$this->live} template {$template}");
    config(['database.connections.rec' => ['database' => $this->live] + config('database.connections.pgsql')]);
    $this->defaultConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('rec');
    // As the application binds it: the configuration of a live connection, with its name.
    app()->bind(DatabaseSwap::class, fn () => new DatabaseSwap(DB::connection('rec')->getConfig()));
    app()->instance(DatabaseRestorer::class, new CopyRestorer($this->snapshot));

    // Somebody who keeps the instance running in every state.
    $this->operator = account('keeper', operator: true);
    // The newest log entry of the backup: how the current database is recognised.
    DB::table('audit_entries')->insert(['occurred_at' => now(), 'action' => 'user.lock', 'actor_type' => 'cli', 'context' => '{}', 'outcome' => 'done']);
});

afterEach(function () {
    DB::purge('rec');
    DB::setDefaultConnection($this->defaultConnection);
    foreach (databasesStarting($this->live) as $name) {
        databasePdo('postgres')->exec("drop database {$name} with (force)");
    }
    File::deleteDirectory($this->backupDir);
});

it('ends every session and remember me', function () {
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $this->operator->id, 'payload' => 'x', 'last_activity' => time()]);
    DB::table('users')->update(['remember_token' => 'remembered', 'sign_in_epoch' => 7]);
    takeBackup($this->live, $this->snapshot);

    restoreOutput();

    $user = DB::table('users')->first();
    expect(DB::table('sessions')->count())->toBe(0)
        ->and($user->remember_token)->toBeNull()
        // Above any number a session of after the backup can carry.
        ->and((int) $user->sign_in_epoch)->toBeGreaterThan(1_000_000);
});

it('revokes open invitations, recovery and setup links, and leaves the used ones', function () {
    $open = invite();
    $recovery = invite(['kind' => 'recovery', 'for_user_id' => $this->operator->id]);
    $redeemed = invite(['redeemed_at' => now(), 'redeemed_by_user_id' => $this->operator->id]);
    takeBackup($this->live, $this->snapshot);

    restoreOutput();

    $revoked = DB::table('invitations')->whereNotNull('revoked_at')->pluck('id')->all();
    expect($revoked)->toEqualCanonicalizing([$open, $recovery])->not->toContain($redeemed);
});

it('voids confirmation links, pending requests and the mails that wait', function () {
    DB::table('email_confirmations')->insert([
        'user_id' => $this->operator->id, 'email_bidx' => str_repeat('a', 64), 'token_hash' => str_repeat('b', 64),
        'expires_at' => now()->addHour(), 'created_at' => now(),
    ]);
    DB::table('password_reset_tokens')->insert(['email' => 'somebody@example.invalid', 'token' => 'x', 'created_at' => now()]);
    $job = fn (string $command): array => ['queue' => 'default', 'payload' => json_encode(['data' => ['commandName' => $command]]), 'attempts' => 0, 'available_at' => time(), 'created_at' => time()];
    DB::table('jobs')->insert([
        $job(SendQueuedMailable::class),
        $job(SendQueuedNotifications::class),
        $job('App\\Jobs\\SomethingElse'),
    ]);
    DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'exception' => 'x', 'payload' => json_encode(['data' => ['commandName' => SendQueuedMailable::class]])]);
    takeBackup($this->live, $this->snapshot);

    restoreOutput();

    expect(DB::table('email_confirmations')->whereNull('used_at')->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('revokes again the API tokens and satellites revoked since the backup', function () {
    $kept = $this->operator->createToken('kept', ['catalog.browse']);
    $revoked = $this->operator->createToken('lost laptop', ['catalog.browse']);
    $living = satellite('attic');
    $gone = satellite('cellar');
    takeBackup($this->live, $this->snapshot);
    DB::table('personal_access_tokens')->where('id', $revoked->accessToken->id)->delete();
    DB::table('satellites')->where('id', $gone->id)->update(['revoked_at' => now()]);
    $gone->tokens()->delete();

    $output = restoreOutput();

    expect(DB::table('personal_access_tokens')->pluck('name')->all())->toBe(['kept', 'satellite'])
        ->and(DB::table('personal_access_tokens')->where('id', $kept->accessToken->id)->exists())->toBeTrue()
        ->and(DB::table('satellites')->where('id', $gone->id)->value('revoked_at'))->not->toBeNull()
        ->and(DB::table('satellites')->where('id', $living->id)->value('revoked_at'))->toBeNull()
        ->and($output)->toContain('lost laptop')->toContain('cellar')->not->toContain('attic');
});

it('counts a token with the same id but another hash as revoked', function () {
    $token = $this->operator->createToken('laptop', ['catalog.browse']);
    takeBackup($this->live, $this->snapshot);
    // As after an earlier restore: the id was given out again.
    DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['token' => str_repeat('c', 64)]);

    restoreOutput();

    expect(DB::table('personal_access_tokens')->count())->toBe(0);
});

it('locks the accounts locked since the backup and brings removed ones back locked', function () {
    $locked = account('locked');
    $removed = account('removed');
    $fine = account('fine');
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->where('id', $locked->id)->update(['locked_at' => now()]);
    DB::table('users')->where('id', $removed->id)->delete();

    $output = restoreOutput();

    expect(DB::table('users')->whereNotNull('locked_at')->orderBy('username')->pluck('username')->all())->toBe(['locked', 'removed'])
        ->and(DB::table('users')->where('id', $fine->id)->value('locked_at'))->toBeNull()
        ->and($output)->toContain('locked again: #'.$locked->id.' locked')
        ->toContain('removed since the backup, back and locked: #'.$removed->id.' removed');
});

it('only reports rights the backup gives back', function () {
    $demoted = account('demoted', operator: true);
    takeBackup($this->live, $this->snapshot);
    $demoted = User::query()->findOrFail($demoted->id);
    $demoted->syncRoles(['user']);

    $output = restoreOutput();

    expect(User::query()->findOrFail($demoted->id)->getRoleNames()->all())->toBe(['operator'])
        ->and(DB::table('users')->where('id', $demoted->id)->value('locked_at'))->toBeNull()
        ->and($output)->toContain('Check by hand, not changed: #'.$demoted->id.' demoted')
        ->toContain('in the current database: user');
});

it('never locks the last operator, and says so', function () {
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->where('id', $this->operator->id)->update(['locked_at' => now()]);

    $output = restoreOutput();

    expect(DB::table('users')->where('id', $this->operator->id)->value('locked_at'))->toBeNull()
        ->and($output)->toContain('WARNING: #'.$this->operator->id.' keeper')->toContain('NOT locked');
});

it('locks an operator when another one stays', function () {
    $second = account('second', operator: true);
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->where('id', $second->id)->update(['locked_at' => now()]);

    restoreOutput();

    expect(DB::table('users')->where('id', $second->id)->value('locked_at'))->not->toBeNull();
});

it('restores when the current database is empty, and says that nothing was compared', function (Closure $damage) {
    $this->operator->createToken('laptop', ['catalog.browse']);
    takeBackup($this->live, $this->snapshot);
    $damage();

    $output = restoreOutput();

    expect($output)->toContain('Not compared with the current database')
        ->and(DB::table('users')->count())->toBe(1)
        ->and(DB::table('personal_access_tokens')->count())->toBe(1)
        ->and(DB::table('users')->value('locked_at'))->toBeNull();
})->with([
    'without tables' => [fn () => DB::statement('drop schema public cascade') && DB::statement('create schema public')],
    'without accounts' => [fn () => DB::table('users')->delete()],
    // A fresh instance that was set up again, or one restored further back before.
    'another history' => [fn () => DB::statement('alter table audit_entries disable trigger user') && DB::table('audit_entries')->delete()],
]);

it('keeps the database in use unchanged when the run stops before the swap', function () {
    $token = $this->operator->createToken('laptop', ['catalog.browse']);
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $this->operator->id, 'payload' => 'x', 'last_activity' => time()]);
    takeBackup($this->live, $this->snapshot);
    app()->bind(DatabaseSwap::class, fn () => new class(config('database.connections.rec')) extends DatabaseSwap
    {
        public function swap(string $replacement, string $kept): void
        {
            throw new RestoreFailed('stopped before the swap');
        }
    });

    $this->artisan('tesserarr:restore', ['file' => RECONCILE_DUMP])->assertExitCode(1);

    expect(databasesStarting($this->live))->toEqualCanonicalizing([$this->live, $this->snapshot])
        ->and(DB::table('sessions')->count())->toBe(1)
        ->and(DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->exists())->toBeTrue();
});

it('shows the same list with --dry-run and changes nothing', function () {
    $this->operator->createToken('lost laptop', ['catalog.browse']);
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $this->operator->id, 'payload' => 'x', 'last_activity' => time()]);
    takeBackup($this->live, $this->snapshot);
    DB::table('personal_access_tokens')->delete();

    // The application may keep running: a session of it stays open.
    $running = databasePdo($this->live);
    $output = restoreOutput(['--dry-run' => true]);
    $running = null;

    expect($output)->toContain('lost laptop')->toContain('A restore would end: 1 session(s)')->toContain('Would be taken over')->toContain('Nothing was changed')
        ->and(databasesStarting($this->live))->toEqualCanonicalizing([$this->live, $this->snapshot])
        ->and(DB::table('sessions')->count())->toBe(1)
        ->and(DB::table('audit_entries')->count())->toBe(1);
});

it('ends access after a restore by hand, without comparing', function () {
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $this->operator->id, 'payload' => 'x', 'last_activity' => time()]);
    $open = invite();
    $this->operator->createToken('laptop', ['catalog.browse']);

    $code = Artisan::call('tesserarr:restore', ['--after-manual-restore' => true]);

    expect($code)->toBe(0)
        ->and(DB::table('sessions')->count())->toBe(0)
        ->and(DB::table('invitations')->where('id', $open)->value('revoked_at'))->not->toBeNull()
        ->and(DB::table('personal_access_tokens')->count())->toBe(1)
        ->and(DB::table('audit_entries')->where('action', 'database.restore')->count())->toBe(1);
});

it('refuses options that do not go together', function (array $with) {
    $this->artisan('tesserarr:restore', $with)->expectsOutputToContain('Nothing was changed')->assertExitCode(1);
})->with([
    'a file after a manual restore' => [['file' => RECONCILE_DUMP, '--after-manual-restore' => true]],
    'a preview without a file' => [['--dry-run' => true]],
]);

it('writes an audit entry of the console after a restore', function () {
    $second = account('second');
    DB::table('users')->where('id', $second->id)->update(['email_confirmed_at' => now()]);
    $token = $this->operator->createToken('lost laptop', ['catalog.browse']);
    DB::table('password_reset_tokens')->insert(['email' => 'somebody@example.invalid', 'token' => 'x', 'created_at' => now()]);
    takeBackup($this->live, $this->snapshot);
    DB::table('personal_access_tokens')->delete();
    DB::table('users')->where('id', $second->id)->update(['locked_at' => now()]);

    $output = restoreOutput();

    $entry = AuditEntry::query()->where('action', 'database.restore')->sole();
    expect($entry->actor_type)->toBe('cli')
        ->and($entry->context['backup'])->toBe(RECONCILE_DUMP)
        ->and($entry->context['compared'])->toBeTrue()
        ->and($entry->context['accesses_revoked'])->toBe([$token->accessToken->id])
        ->and($entry->context['accounts_locked'])->toBe([$second->id])
        ->and(AuditEntry::query()->where('action', 'token.revoke')->count())->toBe(1);
    $everything = $output.json_encode(AuditEntry::query()->get()->toArray());
    expect($everything)->not->toContain($token->accessToken->token)
        ->not->toContain($token->plainTextToken)
        ->not->toContain('@example.invalid');
});
