<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Database\Backup\DatabaseRestorer;
use App\Database\Backup\DatabaseSwap;
use App\Database\Backup\RestoreFailed;
use App\Database\InstanceIdentity;
use App\Mail\SignInPausedMail;
use App\Mail\WithoutKeyPolicy;
use App\Mfa\SignInEpoch;
use App\Models\User;
use App\Privacy\BlindIndex;
use App\Privacy\EmailConfirmation;
use App\Privacy\PiiEncrypter;
use App\Satellites\Satellite;
use App\Settings\Settings;
use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// What tesserarr:restore does between loading a backup and putting it in use
// (ADR-0034). Real databases with the real schema: "the backup" is a copy of
// the database at one moment, and the test changes the database in use after it.
// Helpers for whole databases: tests/Support/Databases.php.

const RECONCILE_DUMP = 'pre-migrate-20261201T101500.000001Z-bbbbbbbb-0.1.0.dump';

/** Loads "the backup": the database the test copied, in place of pg_restore. */
final class CopyRestorer implements DatabaseRestorer
{
    public ?Closure $during = null;

    public function __construct(public string $snapshot) {}

    public function verify(string $path): void {}

    public function restore(string $path, string $database): void
    {
        databasePdo('postgres')->exec("drop database {$database}");
        databasePdo('postgres')->exec("create database {$database} template {$this->snapshot}");
        if ($this->during !== null) {
            ($this->during)();
        }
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

function restoreRefused(array $with = []): string
{
    $database = (string) config('database.connections.rec.database');
    DB::purge('rec');
    waitUntilUnused($database);
    $code = Artisan::call('tesserarr:restore', $with + ['file' => RECONCILE_DUMP]);
    $output = Artisan::output();
    expect($code)->toBe(1, $output);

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
    $this->restorer = new CopyRestorer($this->snapshot);
    app()->instance(DatabaseRestorer::class, $this->restorer);

    // Somebody who keeps the instance running in every state.
    $this->operator = account('keeper', operator: true);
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
        ->and(Auth::guard('web')->getProvider()->retrieveByToken($user->id, 'remembered'))->toBeNull()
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
    // An address change waiting for its link, beside a confirmed address.
    DB::table('account_email_claims')->insert([
        ['user_id' => $this->operator->id, 'bidx' => str_repeat('c', 64), 'kind' => 'confirmed', 'reserved_until' => null],
        ['user_id' => $this->operator->id, 'bidx' => str_repeat('a', 64), 'kind' => 'pending', 'reserved_until' => now()->addDay()],
    ]);
    DB::table('users')->where('id', $this->operator->id)->update([
        'pending_email' => 'x', 'pending_email_bidx' => str_repeat('a', 64), 'pending_email_reserved_until' => now()->addDay(),
    ]);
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
        ->and(DB::table('account_email_claims')->pluck('kind')->all())->toBe(['confirmed'])
        ->and(DB::table('users')->where('id', $this->operator->id)->first(['pending_email', 'pending_email_bidx', 'pending_email_reserved_until']))
        ->toEqual((object) ['pending_email' => null, 'pending_email_bidx' => null, 'pending_email_reserved_until' => null])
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

it('keeps exactly one operator open when all would be locked: the one seen last', function () {
    $second = account('second', operator: true);
    $removed = account('removed', operator: true);
    $seen = fn (User $user, int $at) => DB::table('sessions')->insert(['id' => 's'.$user->id, 'user_id' => $user->id, 'payload' => 'x', 'last_activity' => $at]);
    takeBackup($this->live, $this->snapshot);
    $seen($this->operator, time() - 500);
    $seen($second, time() - 10);
    $seen($removed, time());
    DB::table('users')->whereIn('id', [$this->operator->id, $second->id])->update(['locked_at' => now()]);
    DB::table('users')->where('id', $removed->id)->delete();

    $output = restoreOutput();

    expect(DB::table('users')->whereNull('locked_at')->pluck('username')->all())->toBe(['second'])
        ->and($output)->toContain('WARNING: #'.$second->id.' second was locked since the backup and stays open as the only operator')
        ->toContain('password, second factors and identities')
        ->not->toContain('Nothing was revoked');
});

it('says nothing contradictory when the only operator was locked', function () {
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->where('id', $this->operator->id)->update(['locked_at' => now()]);

    $output = restoreOutput(['--dry-run' => true]);

    expect($output)->toContain('keeper was locked since the backup and would stay open')
        ->not->toContain('Nothing was revoked');
});

// The choice is made on what the restored database holds after the switching off, not on what was read before it.
it('leaves open an operator who still has a way after the switching off, not the one seen last', function (string $way) {
    $second = account('second', operator: true);
    if ($way === 'passkey') {
        DB::table('users')->where('id', $this->operator->id)->update(['password' => null]);
        passkeyOf($this->operator, 'b2xk');
    }
    $seen = fn (User $user, int $at) => DB::table('sessions')->insert(['id' => 's'.$user->id, 'user_id' => $user->id, 'payload' => 'x', 'last_activity' => $at]);
    takeBackup($this->live, $this->snapshot);
    $seen($this->operator, time());
    $seen($second, time() - 500);
    // A recovery after the backup switched off the way of the operator seen last; then both were locked.
    DB::table('users')->where('id', $this->operator->id)->update(['sign_ins_disabled_at' => now()] + ($way === 'password' ? ['password_disabled_at' => now()] : []));
    DB::table('passkeys')->update(['disabled_at' => now()]);
    DB::table('users')->update(['locked_at' => now()]);

    $output = restoreOutput();

    expect(DB::table('users')->whereNull('locked_at')->pluck('username')->all())->toBe(['second'])
        ->and($output)->toContain('#'.$second->id.' second was locked since the backup and stays open as the only operator')
        ->not->toContain('tesserarr:invite:recovery');
})->with(['password', 'passkey']);

// Bound by auto-link, without a factor of its own: every sign-in through it is turned away.
it('does not count an identity that waits for a factor the account does not hold', function () {
    $second = account('second', operator: true);
    DB::table('users')->where('id', $this->operator->id)->update(['password' => null]);
    DB::table('identities')->insert(['user_id' => $this->operator->id, 'method' => 'oidc', 'provider_key' => 'oidc:'.provider($second), 'subject' => 'bound', 'requires_own_factor' => true]);
    DB::table('identities')->where('user_id', $second->id)->delete();
    DB::table('sessions')->insert(['id' => 's', 'user_id' => $this->operator->id, 'payload' => 'x', 'last_activity' => time()]);
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->update(['locked_at' => now()]);

    $output = restoreOutput();

    expect(DB::table('users')->whereNull('locked_at')->pluck('username')->all())->toBe(['second'])
        ->and($output)->toContain('#'.$second->id.' second was locked since the backup and stays open as the only operator');
});

it('still leaves one operator open and names the way back when none of them can sign in any more', function () {
    $second = account('second', operator: true);
    DB::table('sessions')->insert(['id' => 's', 'user_id' => $second->id, 'payload' => 'x', 'last_activity' => time()]);
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->update(['sign_ins_disabled_at' => now(), 'password_disabled_at' => now(), 'locked_at' => now()]);

    $output = restoreOutput();

    expect(DB::table('users')->whereNull('locked_at')->count())->toBe(1)
        ->and($output)->toContain('stays open as the only operator')->toContain('tesserarr:invite:recovery --id=');
});

it('locks an operator when another one stays', function () {
    $second = account('second', operator: true);
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->where('id', $second->id)->update(['locked_at' => now()]);

    restoreOutput();

    expect(DB::table('users')->where('id', $second->id)->value('locked_at'))->not->toBeNull();
});

it('refuses a backup it cannot compare, and restores it only when told', function (Closure $damage, string $reason) {
    $this->operator->createToken('laptop', ['catalog.browse']);
    takeBackup($this->live, $this->snapshot);
    $damage();

    $refused = restoreRefused();
    expect($refused)->toContain($reason)->toContain('--without-comparison')->toContain('unchanged and open')
        ->and(databasesStarting($this->live))->toEqualCanonicalizing([$this->live, $this->snapshot]);

    $preview = restoreOutput(['--dry-run' => true]);
    expect($preview)->toContain('would be back')->not->toContain('are back');

    $output = restoreOutput(['--without-comparison' => true]);
    expect($output)->toContain('Not compared with the current database')->toContain('are back')
        ->and(DB::table('users')->count())->toBe(1)
        ->and(DB::table('personal_access_tokens')->count())->toBe(1)
        ->and(DB::table('users')->value('locked_at'))->toBeNull();
})->with([
    'without tables' => [fn () => DB::statement('drop schema public cascade') && DB::statement('create schema public'), 'holds no accounts'],
    'without accounts' => [fn () => DB::table('users')->delete(), 'holds no accounts'],
    'damaged' => [fn () => DB::statement('alter table personal_access_tokens rename column token to broken'), 'could not be read'],
    'of another installation' => [fn () => DB::table('instance_identity')->update(['instance_uuid' => (string) Str::uuid()]), 'another installation'],
]);

/** A swap whose reader is lost, or cannot be opened at all. */
function swapWithReader(string $reader): void
{
    app()->bind(DatabaseSwap::class, fn () => new class(DB::connection('rec')->getConfig(), $reader) extends DatabaseSwap
    {
        public function __construct(array $connection, private readonly string $reader)
        {
            parent::__construct($connection);
        }

        public function openReader(): ?Connection
        {
            return $this->reader === 'none' ? null : parent::openReader();
        }

        public function close(): void
        {
            parent::close();
            if ($this->reader === 'lost') {
                endSessionsOf($this->database());
            }
        }
    });
}

function endSessionsOf(string $database): void
{
    databasePdo('postgres')->query("select pg_terminate_backend(pid, 5000) from pg_stat_activity where datname = '{$database}' and backend_type = 'client backend'");
}

it('does not swap when the connection to the current database is lost before it is read', function (array $with) {
    $this->operator->createToken('lost laptop', ['catalog.browse']);
    takeBackup($this->live, $this->snapshot);
    DB::table('personal_access_tokens')->delete();
    swapWithReader('lost');

    $output = restoreRefused($with);

    expect($output)->toContain('was lost while reading it')->toContain('unchanged and open')
        ->and(databasesStarting($this->live))->toEqualCanonicalizing([$this->live, $this->snapshot])
        ->and(DB::table('personal_access_tokens')->count())->toBe(0);
})->with(['as usual' => [[]], 'even without comparison' => [['--without-comparison' => true]]]);

it('has read everything before the load: a session lost during it changes nothing', function () {
    $this->operator->createToken('lost laptop', ['catalog.browse']);
    takeBackup($this->live, $this->snapshot);
    DB::table('personal_access_tokens')->delete();
    $live = $this->live;
    $this->restorer->during = fn () => endSessionsOf($live);

    $output = restoreOutput();

    expect($output)->toContain('lost laptop')->not->toContain('Not compared')
        ->and(DB::table('personal_access_tokens')->count())->toBe(0);
});

it('refuses when the current database cannot be opened', function () {
    takeBackup($this->live, $this->snapshot);
    swapWithReader('none');

    expect(restoreRefused())->toContain('could not be opened');
    expect(restoreOutput(['--without-comparison' => true]))->toContain('Not compared');
});

it('still compares when the log of the current database is gone', function () {
    DB::table('audit_entries')->insert(['occurred_at' => now(), 'action' => 'user.lock', 'actor_type' => 'cli', 'context' => '{}', 'outcome' => 'done']);
    $this->operator->createToken('lost laptop', ['catalog.browse']);
    takeBackup($this->live, $this->snapshot);
    DB::table('personal_access_tokens')->delete();
    // As the retention does it, after long enough.
    DB::statement('alter table audit_entries disable trigger user');
    DB::table('audit_entries')->delete();
    DB::statement('alter table audit_entries enable trigger user');

    $output = restoreOutput();

    expect($output)->toContain('lost laptop')->not->toContain('Not compared')
        ->and(DB::table('personal_access_tokens')->count())->toBe(0);
});

it('takes what the newer backup holds and the database in use lacks as revoked', function () {
    // A, an older backup; then a token and an account; then B; then both are taken away again by restoring A.
    takeBackup($this->live, $this->snapshot);
    $newer = $this->live.'_newer';
    $this->operator->createToken('second phone', ['catalog.browse']);
    $later = account('later');
    takeBackup($this->live, $newer);
    restoreOutput();
    expect(DB::table('personal_access_tokens')->count())->toBe(0);

    $this->travel(2)->seconds();
    $this->restorer->snapshot = $newer;
    $output = restoreOutput();

    expect($output)->toContain('second phone')->toContain('back and locked: #'.$later->id.' later')
        ->and(DB::table('personal_access_tokens')->count())->toBe(0)
        ->and(DB::table('users')->where('id', $later->id)->value('locked_at'))->not->toBeNull();
});

it('keeps the database in use unchanged when it is stopped during the swap', function () {
    $this->operator->createToken('lost laptop', ['catalog.browse']);
    takeBackup($this->live, $this->snapshot);
    DB::table('personal_access_tokens')->delete();
    app()->bind(DatabaseSwap::class, fn () => new class(DB::connection('rec')->getConfig()) extends DatabaseSwap
    {
        private int $renames = 0;

        protected function rename(string $from, string $to): void
        {
            if (++$this->renames === 2) {
                throw new RestoreFailed('stopped between the two renames');
            }
            parent::rename($from, $to);
        }
    });

    $output = restoreRefused();

    expect($output)->toContain('unchanged and open')
        ->and(databasesStarting($this->live))->toEqualCanonicalizing([$this->live, $this->snapshot])
        ->and(DB::table('personal_access_tokens')->count())->toBe(0);
});

it('does not warn about its lock after a failed restore', function () {
    takeBackup($this->live, $this->snapshot);
    $this->restorer->during = fn () => throw new RestoreFailed('pg_restore exited with code 1');
    // One swap for the command and its lock, as in the application.
    app()->instance(DatabaseSwap::class, new DatabaseSwap(DB::connection('rec')->getConfig()));
    $logged = [];
    Log::listen(function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message;
    });

    restoreRefused();

    expect($logged)->toContain('restore.failed')->not->toContain('restore.unlock_failed');
});

/** A backup of before the migration $before; by default satellites, sign-in epochs and the instance number. */
function olderBackup(string $snapshot, string $before = '2026_12_02_200000'): void
{
    databasePdo('postgres')->exec("create database {$snapshot} template template0");
    config(['database.connections.rec_old' => ['database' => $snapshot] + config('database.connections.pgsql')]);
    $files = array_filter(glob(database_path('migrations/*.php')), static fn (string $file): bool => basename($file) < $before);
    Artisan::call('migrate', ['--database' => 'rec_old', '--path' => array_values($files), '--realpath' => true, '--force' => true]);
}

it('compares a backup of an older schema, and keeps the number of the installation', function () {
    $gone = account('gone');
    $this->operator->createToken('lost laptop', ['catalog.browse']);
    olderBackup($this->snapshot);
    foreach (['users' => ['id', 'username', 'display_name', 'password', 'created_at', 'updated_at'], 'personal_access_tokens' => ['id', 'tokenable_type', 'tokenable_id', 'name', 'token', 'abilities', 'created_at', 'updated_at']] as $table => $columns) {
        foreach (DB::table($table)->get() as $row) {
            DB::connection('rec_old')->table($table)->insert(array_intersect_key((array) $row, array_flip($columns)));
        }
    }
    DB::purge('rec_old');
    waitUntilUnused($this->snapshot);
    $number = DB::table('instance_identity')->value('instance_uuid');
    DB::table('personal_access_tokens')->delete();
    DB::table('users')->where('id', $gone->id)->update(['locked_at' => now()]);

    $output = restoreOutput();

    expect($output)->toContain('lost laptop')->toContain('locked again: #'.$gone->id.' gone')
        ->and(DB::table('personal_access_tokens')->count())->toBe(0)
        ->and(DB::table('users')->where('id', $gone->id)->value('locked_at'))->not->toBeNull()
        ->and(DB::table('instance_identity')->value('instance_uuid'))->toBe($number);

    // The migrations that follow leave the number as it is.
    expect(Artisan::call('migrate', ['--database' => 'rec', '--force' => true]))->toBe(0)
        ->and(DB::table('instance_identity')->pluck('instance_uuid')->all())->toBe([$number]);
});

it('reports the ways in that come back, and changes none of them', function () {
    $user = account('traveller');
    $share = DB::table('media_shares')->insertGetId(['name' => 'Films', 'site_type' => 'central', 'root_path' => '/srv/films']);
    $grant = fn (?int $who, string $path): int => (int) DB::table('grants')->insertGetId(['media_share_id' => $share, 'user_id' => $who, 'relative_path' => $path]);
    $passkey = DB::table('passkeys')->insertGetId(['user_id' => $user->id, 'name' => 'old phone', 'credential_id' => 'cred-1', 'credential' => '{}']);
    $identity = DB::table('identities')->insertGetId(['user_id' => $user->id, 'method' => 'oidc', 'provider_key' => 'acme', 'subject' => 'subject-1']);
    $code = str_repeat('d', 64);
    DB::table('recovery_codes')->insert(['user_id' => $user->id, 'factor' => 'totp', 'factor_ref' => 'x', 'code_hash' => $code]);
    DB::table('users')->where('id', $user->id)->update(['two_factor_secret' => 'sealed-old', 'two_factor_confirmed_at' => now()]);
    $userRule = $grant($user->id, 'private');
    $everybodyRule = $grant(null, '');
    takeBackup($this->live, $this->snapshot);
    DB::table('passkeys')->where('id', $passkey)->delete();
    DB::table('identities')->where('id', $identity)->delete();
    DB::table('recovery_codes')->update(['used_at' => now()]);
    DB::table('users')->where('id', $user->id)->update(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'password' => 'changed-hash']);
    DB::table('grants')->delete();

    $expected = [
        'passkey "old phone" removed', 'authenticator app removed or replaced', 'sign-in identity oidc/acme unlinked',
        'password changed', '1 recovery code(s) used or replaced',
        'on "Films" "private" removed', 'tesserarr:grant:set --rule='.$userRule.' --remove',
        '(whole share) removed', 'tesserarr:grant:set --rule='.$everybodyRule.' --remove', 'tesserarr:user:lock --id='.$user->id,
    ];
    $preview = restoreOutput(['--dry-run' => true]);
    expect($preview)->toContain(...$expected)->toContain('Would come back')
        ->and(DB::table('passkeys')->count())->toBe(0);

    $output = restoreOutput();

    expect($output)->toContain(...$expected)->toContain('Came back and was not changed')
        ->not->toContain('Nothing was revoked')->not->toContain($code)->not->toContain('sealed-old')->not->toContain('changed-hash')->not->toContain('subject-1')
        ->and(DB::table('passkeys')->count())->toBe(1)
        ->and(DB::table('grants')->count())->toBe(2)
        ->and(AuditEntry::query()->where('action', 'database.restore')->sole()->context['accounts_to_check'])->toBe([$user->id]);
});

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
        ->and(DB::table('audit_entries')->count())->toBe(0);
});

it('ends access after a restore by hand, without comparing', function () {
    $ahead = time() + 100000;
    DB::table('users')->update(['sign_in_epoch' => $ahead]);
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $this->operator->id, 'payload' => 'x', 'last_activity' => time()]);
    $open = invite();
    $this->operator->createToken('laptop', ['catalog.browse']);

    $code = Artisan::call('tesserarr:restore', ['--after-manual-restore' => true]);

    expect($code)->toBe(0)
        ->and((int) DB::table('users')->value('sign_in_epoch'))->toBeGreaterThan($ahead)
        ->and(DB::table('sessions')->count())->toBe(0)
        ->and(DB::table('invitations')->where('id', $open)->value('revoked_at'))->not->toBeNull()
        ->and(DB::table('personal_access_tokens')->count())->toBe(1)
        ->and(DB::table('audit_entries')->where('action', 'database.restore')->count())->toBe(1);
});

it('does not report success after a restore by hand into an empty database', function () {
    DB::statement('drop schema public cascade');
    DB::statement('create schema public');

    $code = Artisan::call('tesserarr:restore', ['--after-manual-restore' => true]);

    expect($code)->toBe(1)
        ->and(Artisan::output())->toContain('load the dump with pg_restore first')->not->toContain('Ended in');
});

it('refuses options that do not go together', function (array $with) {
    $this->artisan('tesserarr:restore', $with)->expectsOutputToContain('Nothing was changed')->assertExitCode(1);
})->with([
    'a file after a manual restore' => [['file' => RECONCILE_DUMP, '--after-manual-restore' => true]],
    'a preview without a file' => [['--dry-run' => true]],
    'without comparison and without a file' => [['--without-comparison' => true]],
    'without comparison in a preview' => [['file' => RECONCILE_DUMP, '--dry-run' => true, '--without-comparison' => true]],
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

it('suggests commands of fixed words and numbers only, whatever folders and accounts are called', function (string $name) {
    $user = account('victim');
    DB::table('users')->where('id', $user->id)->update(['username' => $name]);
    $share = DB::table('media_shares')->insertGetId(['name' => $name, 'site_type' => 'central', 'root_path' => '/srv/films']);
    $rule = DB::table('grants')->insertGetId(['media_share_id' => $share, 'user_id' => $user->id, 'relative_path' => $name]);
    DB::table('passkeys')->insert(['user_id' => $user->id, 'name' => $name, 'credential_id' => 'cred-2', 'credential' => '{}']);
    takeBackup($this->live, $this->snapshot);
    DB::table('grants')->delete();
    DB::table('passkeys')->delete();

    $output = restoreOutput(['--dry-run' => true]);

    $commands = array_values(array_filter(array_map('trim', explode("\n", $output)), static fn (string $line): bool => str_starts_with($line, 'tesserarr:')));
    expect($commands)->toEqualCanonicalizing(['tesserarr:user:lock --id='.$user->id, 'tesserarr:grant:set --rule='.$rule.' --remove'])
        // The name is shown, as text.
        ->and($output)->toContain($name);
})->with([
    'a substitution' => ['$(id)'],
    'backticks' => ['`id`'],
    'quotes' => ['a" ; id ; "\''],
    'a leading minus' => ['--all'],
]);

it('takes the suggested commands as they are written', function () {
    $user = account('traveller');
    $share = DB::table('media_shares')->insertGetId(['name' => 'Films', 'site_type' => 'central', 'root_path' => '/srv/films']);
    $rule = DB::table('grants')->insertGetId(['media_share_id' => $share, 'user_id' => $user->id, 'relative_path' => '$(id)']);

    $this->artisan('tesserarr:grant:set', ['--rule' => (string) $rule, '--remove' => true])->assertExitCode(0);
    $this->artisan('tesserarr:user:lock', ['--id' => (string) $user->id])->assertExitCode(0);

    expect(DB::table('grants')->count())->toBe(0)
        ->and(DB::table('users')->where('id', $user->id)->value('locked_at'))->not->toBeNull();
    $this->artisan('tesserarr:grant:set', ['--rule' => (string) $rule, '--remove' => true])->assertExitCode(1);
    $this->artisan('tesserarr:grant:set', ['--rule' => '1'])->assertExitCode(1);
    $this->artisan('tesserarr:user:lock', ['--id' => '1 or 1=1'])->assertExitCode(1);
    $this->artisan('tesserarr:user:lock', ['username' => 'keeper', '--id' => (string) $user->id])->assertExitCode(1);
});

/** An OIDC provider and the identity of $user at it. */
function provider(User $user, array $with = []): int
{
    $id = (int) DB::table('oidc_providers')->insertGetId($with + [
        'slug' => 'p'.Str::random(6), 'display_name' => 'Acme', 'issuer' => 'https://id.example.invalid',
        'client_id' => 'client', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('identities')->insert(['user_id' => $user->id, 'method' => 'oidc', 'provider_key' => 'oidc:'.$id, 'subject' => Str::random(8)]);

    return $id;
}

function switched(string $key, mixed $value): void
{
    DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value)]);
}

it('switches off again the methods and providers switched off or removed since the backup', function () {
    $disabled = provider($this->operator);
    $removed = provider($this->operator, ['display_name' => 'Old IdP']);
    switched('login.plex.enabled', true);
    takeBackup($this->live, $this->snapshot);
    DB::table('oidc_providers')->where('id', $disabled)->update(['enabled' => false]);
    DB::table('oidc_providers')->where('id', $removed)->delete();
    switched('login.plex.enabled', false);
    switched('login.passkey.enabled', false);

    $preview = restoreOutput(['--dry-run' => true]);
    expect($preview)->toContain('Switched off again: sign-in method plex');
    $output = restoreOutput();

    $settings = DB::table('app_settings')->pluck('value', 'key');
    expect(DB::table('oidc_providers')->where('enabled', true)->count())->toBe(0)
        ->and($settings['login.plex.enabled'])->toBe('false')
        ->and($settings['login.passkey.enabled'])->toBe('false')
        ->and($output)->toContain('sign-in provider #'.$disabled.' "Acme"')->toContain('"Old IdP"')
        ->toContain('sign-in method passkey')->not->toContain('STAYS');
});

it('leaves on what the last operator needs to sign in, and warns', function () {
    $only = provider($this->operator);
    DB::table('users')->where('id', $this->operator->id)->update(['password' => null]);
    takeBackup($this->live, $this->snapshot);
    DB::table('oidc_providers')->where('id', $only)->update(['enabled' => false]);
    DB::table('users')->where('id', $this->operator->id)->update(['password' => 'set-meanwhile']);

    $output = restoreOutput();

    expect((bool) DB::table('oidc_providers')->value('enabled'))->toBeTrue()
        ->and($output)->toContain('WARNING: sign-in provider #'.$only.' "Acme" was switched off since the backup and STAYS ON')
        ->not->toContain('Nothing was revoked');
});

it('reports the second factor rules the backup loosens, and changes none', function () {
    $id = provider($this->operator, ['mfa_trust' => 'trust', 'auto_link_by_verified_email' => true]);
    switched('login.plex.enabled', true);
    switched('login.plex.mfa_trust', 'trust');
    takeBackup($this->live, $this->snapshot);
    DB::table('oidc_providers')->update(['mfa_trust' => 'require_own', 'auto_link_by_verified_email' => false]);
    switched('login.plex.mfa_trust', 'require_own');
    switched('mfa.required', true);

    $output = restoreOutput();

    expect($output)->toContain('the second factor for everybody is off again')
        ->toContain('the second factor of plex is trusted more than before')
        ->toContain('sign-in provider #'.$id.' "Acme" has its second factor trusted more than before')
        ->toContain('links accounts by e-mail address by itself again')
        ->and(DB::table('oidc_providers')->value('mfa_trust'))->toBe('trust')
        ->and(DB::table('app_settings')->where('key', 'mfa.required')->exists())->toBeFalse();
});

it('switches everything off when no operator could sign in before, and names the way back once', function () {
    $other = account('other');
    $first = provider($other);
    $second = provider($other);
    DB::table('users')->where('id', $this->operator->id)->update(['password' => null]);
    switched('login.plex.enabled', true);
    takeBackup($this->live, $this->snapshot);
    DB::table('oidc_providers')->update(['enabled' => false]);
    switched('login.plex.enabled', false);

    $output = restoreOutput();

    expect(DB::table('oidc_providers')->where('enabled', true)->count())->toBe(0)
        ->and(DB::table('app_settings')->where('key', 'login.plex.enabled')->value('value'))->toBe('false')
        ->and($output)->not->toContain('STAYS ON')
        ->toContain('no active operator can sign in')
        ->toContain('tesserarr:invite:recovery --id='.$this->operator->id)
        ->not->toContain('--enable-password')
        ->and(substr_count($output, 'The way back'))->toBe(1);
});

it('leaves at most one of two ways on', function () {
    $first = provider($this->operator);
    $second = provider($this->operator);
    DB::table('users')->where('id', $this->operator->id)->update(['password' => null]);
    takeBackup($this->live, $this->snapshot);
    DB::table('oidc_providers')->update(['enabled' => false]);

    $output = restoreOutput();

    expect(DB::table('oidc_providers')->where('enabled', true)->pluck('id')->all())->toBe([$second])
        ->and(substr_count($output, 'STAYS ON'))->toBe(1)
        ->and($output)->not->toContain('The way back');
});

it('keeps the password of an operator rather than a provider', function () {
    $provider = provider($this->operator);
    takeBackup($this->live, $this->snapshot);
    DB::table('oidc_providers')->update(['enabled' => false]);
    switched('login.password.enabled', false);

    $output = restoreOutput();

    expect((bool) DB::table('oidc_providers')->value('enabled'))->toBeFalse()
        ->and(DB::table('app_settings')->where('key', 'login.password.enabled')->exists())->toBeFalse()
        ->and($output)->toContain('sign-in method password was switched off since the backup and STAYS ON')
        ->toContain('Switched off again: sign-in provider #'.$provider);
});

it('lets an operator back in with the command it names', function () {
    switched('login.password.enabled', false);
    switched('login.passkey.enabled', false);

    $this->artisan('tesserarr:invite:recovery', ['--id' => (string) $this->operator->id, '--enable-password' => true])->assertExitCode(0);
    expect(DB::table('app_settings')->where('key', 'login.password.enabled')->value('value'))->toBe('true')
        ->and(DB::table('invitations')->where('for_user_id', $this->operator->id)->count())->toBe(1);

    DB::table('users')->where('id', $this->operator->id)->update(['locked_at' => now()]);
    $this->artisan('tesserarr:user:unlock', ['--id' => (string) $this->operator->id])->assertExitCode(0);
    expect(DB::table('users')->where('id', $this->operator->id)->value('locked_at'))->toBeNull();
});

it('reports a rule that is active again although its folder was gone since', function () {
    $share = DB::table('media_shares')->insertGetId(['name' => 'Films', 'site_type' => 'central', 'root_path' => '/srv/films']);
    $rule = DB::table('grants')->insertGetId(['media_share_id' => $share, 'user_id' => $this->operator->id, 'relative_path' => 'private']);
    $already = DB::table('grants')->insertGetId(['media_share_id' => $share, 'user_id' => null, 'relative_path' => 'old', 'orphaned_at' => now()]);
    takeBackup($this->live, $this->snapshot);
    // As a scan does it when it finds the folder gone.
    DB::table('grants')->where('id', $rule)->update(['orphaned_at' => now()]);

    $output = restoreOutput();

    expect($output)->toContain('on "Films" "private" switched off since the backup (its folder was gone)')
        ->toContain('tesserarr:grant:set --rule='.$rule.' --remove')
        ->not->toContain('--rule='.$already.' ')
        ->not->toContain('Nothing was revoked');
});

it('logs providers and methods by number and fixed word, whatever a provider is called', function () {
    $name = 'ops@example.org';
    $kept = provider($this->operator, ['display_name' => $name]);
    DB::table('users')->where('id', $this->operator->id)->update(['password' => null]);
    takeBackup($this->live, $this->snapshot);
    DB::table('oidc_providers')->update(['enabled' => false]);

    expect(restoreOutput(['--dry-run' => true]))->toContain($name)->toContain('would stay ON');
    $output = restoreOutput();

    $context = AuditEntry::query()->where('action', 'database.restore')->sole()->context;
    expect($output)->toContain('STAYS ON')->toContain($name)
        ->and($context['providers_kept'])->toBe([$kept])
        ->and($context['methods_kept'])->toBe([])
        ->and(json_encode($context))->not->toContain('example.org');
});

it('logs a switched off provider with an address as its name by number', function () {
    $off = provider($this->operator, ['display_name' => 'ops@example.org', 'mfa_trust' => 'trust']);
    takeBackup($this->live, $this->snapshot);
    DB::table('oidc_providers')->update(['enabled' => false, 'mfa_trust' => 'require_own']);

    expect(restoreOutput())->toContain('ops@example.org');

    $context = AuditEntry::query()->where('action', 'database.restore')->sole()->context;
    expect($context['providers_disabled'])->toBe([$off])
        ->and($context['rules_loosened'])->toBe(1)
        ->and(json_encode($context))->not->toContain('example.org');
});

it('names a changed issuer and a removed provider as what they are', function () {
    $moved = provider(account('mover'), ['display_name' => 'Moved']);
    $removed = provider(account('leaver'), ['display_name' => 'Gone']);
    takeBackup($this->live, $this->snapshot);
    DB::table('identities')->delete();
    DB::table('oidc_providers')->where('id', $moved)->update(['issuer' => 'https://new.example.invalid']);
    DB::table('oidc_providers')->where('id', $removed)->delete();

    $output = restoreOutput();

    expect($output)->toContain('Switched off, its issuer changed since the backup: sign-in provider #'.$moved.' "Moved"')
        ->toContain('Switched off, removed since the backup: sign-in provider #'.$removed.' "Gone"')
        ->not->toContain('Switched off again')
        ->and(DB::table('oidc_providers')->where('enabled', true)->count())->toBe(0);
});

it('says that a provider with a changed issuer stays on', function () {
    $moved = provider($this->operator);
    DB::table('users')->where('id', $this->operator->id)->update(['password' => null]);
    takeBackup($this->live, $this->snapshot);
    DB::table('oidc_providers')->update(['issuer' => 'https://new.example.invalid']);

    expect(restoreOutput())->toContain('sign-in provider #'.$moved.' "Acme" has had its issuer changed since the backup and STAYS ON');
});

it('has no switch for oidc as a method', function () {
    switched('login.oidc.enabled', true);
    takeBackup($this->live, $this->snapshot);
    switched('login.oidc.enabled', false);

    $output = restoreOutput();

    expect($output)->not->toContain('sign-in method oidc')
        ->and(DB::table('app_settings')->where('key', 'login.oidc.enabled')->value('value'))->toBe('true');
});

it('moves a backup without an installation number only when told not to compare', function () {
    $this->operator->createToken('laptop', ['catalog.browse']);
    DB::table('instance_identity')->delete();
    takeBackup($this->live, $this->snapshot);
    // A newly set up installation: its own number and its own accounts.
    InstanceIdentity::ensure(DB::connection('rec'));
    DB::table('users')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('personal_access_tokens')->delete();
    $this->travel(5)->seconds();
    // Its first account has the number the old one had; the number alone says nothing.
    User::factory()->operator()->create(['id' => $this->operator->id, 'username' => 'fresh']);

    expect(restoreRefused())->toContain('no installation number')->toContain('--without-comparison')->toContain('unchanged and open');
    $output = restoreOutput(['--without-comparison' => true]);

    expect($output)->toContain('Not compared with the current database')
        ->and(DB::table('users')->value('locked_at'))->toBeNull()
        ->and(DB::table('personal_access_tokens')->count())->toBe(1);
});

it('reports a second factor that is gone after the restore', function () {
    $totp = account('careful');
    $key = account('keyholder');
    $still = account('both');
    DB::table('users')->where('id', $still->id)->update(['two_factor_secret' => 'sealed', 'two_factor_confirmed_at' => now()]);
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->where('id', $totp->id)->update(['two_factor_secret' => 'sealed-new', 'two_factor_confirmed_at' => now()]);
    DB::table('passkeys')->insert(['user_id' => $key->id, 'name' => 'new key', 'credential_id' => 'cred-9', 'credential' => '{}']);
    DB::table('passkeys')->insert(['user_id' => $still->id, 'name' => 'another', 'credential_id' => 'cred-10', 'credential' => '{}']);

    $output = restoreOutput();

    expect($output)->toContain('#'.$totp->id.' careful: second factor set up since the backup is gone')
        ->toContain('tesserarr:user:lock --id='.$totp->id)
        ->toContain('#'.$key->id.' keyholder: second factor set up since the backup is gone')
        ->not->toContain('#'.$still->id.' both: second factor')
        ->not->toContain('Nothing was revoked')->not->toContain('sealed')
        ->and(AuditEntry::query()->where('action', 'database.restore')->sole()->context['accounts_to_check'])->toBe([$totp->id, $key->id]);
});

it('counts an account or satellite with the same id but another creation time as gone', function () {
    $user = account('somebody');
    $satellite = satellite('attic');
    takeBackup($this->live, $this->snapshot);
    // As after an earlier restore: the numbers were given out again.
    DB::table('users')->where('id', $user->id)->update(['created_at' => now()->addHour()]);
    DB::table('satellites')->where('id', $satellite->id)->update(['created_at' => now()->addHour()]);

    $output = restoreOutput();

    expect($output)->toContain('back and locked: #'.$user->id.' somebody')->toContain('Satellite revoked again: #'.$satellite->id)
        ->and(DB::table('users')->where('id', $user->id)->value('locked_at'))->not->toBeNull()
        ->and(DB::table('satellites')->where('id', $satellite->id)->value('revoked_at'))->not->toBeNull();
});

it('compares a numberless backup that shares a token, also with --without-comparison', function () {
    $this->operator->createToken('kept', ['catalog.browse']);
    $this->operator->createToken('lost laptop', ['catalog.browse']);
    DB::table('instance_identity')->delete();
    takeBackup($this->live, $this->snapshot);
    InstanceIdentity::ensure(DB::connection('rec'));
    // Every account is another one today; only a token is still the same.
    DB::table('users')->update(['created_at' => now()->addHour()]);
    DB::table('personal_access_tokens')->where('name', 'lost laptop')->delete();

    $output = restoreOutput(['--without-comparison' => true]);

    expect($output)->toContain('lost laptop')->not->toContain('Not compared')
        ->and(DB::table('personal_access_tokens')->pluck('name')->all())->toBe(['kept']);
});

/** The type of the sign-in epoch in the database in use. */
function epochType(): string
{
    return (string) DB::table('information_schema.columns')->where('table_name', 'users')->where('column_name', 'sign_in_epoch')->value('data_type');
}

it('takes sign-in epochs beyond 32 bits, whatever the backup holds', function (string $before) {
    olderBackup($this->snapshot, $before);
    $columns = array_flip(['id', 'username', 'display_name', 'password', 'created_at', 'updated_at']);
    foreach (DB::table('users')->get() as $row) {
        DB::connection('rec_old')->table('users')->insert(array_intersect_key((array) $row, $columns));
    }
    if ($before !== '2026_12_02_200000') {
        DB::connection('rec_old')->statement('alter table users alter column sign_in_epoch type integer');
    }
    DB::purge('rec_old');
    waitUntilUnused($this->snapshot);
    $ahead = 3_000_000_000;
    DB::table('users')->update(['sign_in_epoch' => $ahead]);

    restoreOutput();

    expect((int) DB::table('users')->value('sign_in_epoch'))->toBeGreaterThan($ahead)
        ->and(epochType())->toBe('bigint')
        ->and(Artisan::call('migrate', ['--database' => 'rec', '--force' => true]))->toBe(0)
        ->and(epochType())->toBe('bigint');
})->with([
    'a backup without the column' => ['2026_12_02_200000'],
    // As a test installation from before the column was widened has it.
    'a backup with a 32 bit column' => ['2026_12_02_200001'],
]);

it('widens the sign-in epoch of an installation that has the narrow column', function () {
    olderBackup($this->snapshot, '2026_12_30_300000');
    DB::connection('rec_old')->statement('alter table users alter column sign_in_epoch type integer');

    expect(Artisan::call('migrate', ['--database' => 'rec_old', '--force' => true]))->toBe(0)
        ->and(DB::connection('rec_old')->table('information_schema.columns')->where('table_name', 'users')->where('column_name', 'sign_in_epoch')->value('data_type'))->toBe('bigint');
    DB::purge('rec_old');
});

it('leaves open the operator who can sign in with the ways of today', function () {
    provider($this->operator);
    DB::table('users')->where('id', $this->operator->id)->update(['password' => null]);
    $second = account('second', operator: true);
    takeBackup($this->live, $this->snapshot);
    // The first one was seen last.
    DB::table('sessions')->insert(['id' => 'k', 'user_id' => $this->operator->id, 'payload' => 'x', 'last_activity' => time()]);
    DB::table('users')->update(['locked_at' => now()]);
    DB::table('oidc_providers')->update(['enabled' => false]);

    $output = restoreOutput();

    expect(DB::table('users')->whereNull('locked_at')->pluck('id')->all())->toBe([$second->id])
        ->and((bool) DB::table('oidc_providers')->value('enabled'))->toBeFalse()
        ->and($output)->not->toContain('STAYS ON');
});

it('names the way back also when nothing was switched off', function () {
    DB::table('users')->where('id', $this->operator->id)->update(['password' => null]);
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->update(['locked_at' => now()]);

    $output = restoreOutput();

    expect($output)->toContain('no active operator can sign in')
        ->toContain('tesserarr:invite:recovery --id='.$this->operator->id)
        ->not->toContain('Nothing was revoked');
});

it('leaves the sign-in method off when no invitation is issued', function (string $method) {
    switched("login.{$method}.enabled", false);

    $this->artisan('tesserarr:invite:recovery', ['--id' => (string) $this->operator->id, "--enable-{$method}" => true, '--days' => '4'])->assertExitCode(1);

    expect(DB::table('app_settings')->where('key', "login.{$method}.enabled")->value('value'))->toBe('false')
        ->and(DB::table('invitations')->count())->toBe(0);
})->with(['password', 'passkey']);

it('names the way back that switches passkey sign-in on, for an operator with a second factor', function () {
    DB::table('users')->where('id', $this->operator->id)->update(['password' => null, 'two_factor_secret' => 'sealed-old', 'two_factor_confirmed_at' => now()]);
    switched('login.passkey.enabled', false);
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->update(['locked_at' => now()]);
    DB::table('users')->where('id', $this->operator->id)->update(['locked_at' => null]);

    $output = restoreOutput();

    expect($output)->toContain('no active operator can sign in')
        ->toContain('tesserarr:invite:recovery --id='.$this->operator->id.' --enable-passkey')
        ->not->toContain('--enable-password');
});

it('switches passkey sign-in on in the way back for an operator whose factor changed', function () {
    $second = account('second', operator: true);
    DB::table('users')->where('id', $second->id)->update(['two_factor_secret' => 'sealed-old', 'two_factor_confirmed_at' => now()]);
    switched('login.passkey.enabled', false);
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->where('id', $second->id)->update(['two_factor_secret' => 'sealed-new']);

    $output = restoreOutput();

    expect($output)->toContain('tesserarr:invite:recovery --id='.$second->id.' --enable-passkey');
});

it('lifts every account above any epoch a session can carry', function (string $where) {
    // A number ahead of the clock, as after a clock that was set back.
    $ahead = time() + 100000;
    if ($where === 'backup') {
        DB::table('users')->update(['sign_in_epoch' => $ahead]);
    }
    takeBackup($this->live, $this->snapshot);
    if ($where === 'current') {
        DB::table('users')->update(['sign_in_epoch' => $ahead]);
    }

    restoreOutput();

    expect((int) DB::table('users')->value('sign_in_epoch'))->toBeGreaterThan($ahead);
})->with(['in the backup' => ['backup'], 'in the database in use' => ['current']]);

it('ends the sessions of a backup from before the sign-in epoch', function () {
    olderBackup($this->snapshot);
    $columns = array_flip(['id', 'username', 'display_name', 'password', 'created_at', 'updated_at']);
    foreach (DB::table('users')->get() as $row) {
        DB::connection('rec_old')->table('users')->insert(array_intersect_key((array) $row, $columns));
    }
    DB::purge('rec_old');
    waitUntilUnused($this->snapshot);

    restoreOutput();

    expect((int) DB::table('users')->value('sign_in_epoch'))->toBeGreaterThan(1_000_000)
        // The migration that brings the column still runs afterwards.
        ->and(Artisan::call('migrate', ['--database' => 'rec', '--force' => true]))->toBe(0);
    // A session of a file or cookie store from before, without a number or with 0.
    $session = app('session.store');
    $session->flush();
    expect(SignInEpoch::outdated($session, User::query()->findOrFail($this->operator->id)))->toBeTrue();
    $session->put(SignInEpoch::SESSION_KEY, 0);
    expect(SignInEpoch::outdated($session, User::query()->findOrFail($this->operator->id)))->toBeTrue();
});

/** Stores a PGP key the way the account page does; the restore compares the armored text. */
function storeKey(User $user, ?string $armored, ?string $fingerprint = null): void
{
    $user->forceFill([
        'pgp_public_key' => $armored,
        'pgp_key_facts' => $fingerprint === null ? null : json_encode(['reason' => null, 'fingerprint' => $fingerprint, 'expires_at' => null, 'encryption_key_id' => null]),
    ])->save();
}

/** A queued mail to the account without a key, sent at once: whether it went out. */
function mailsPlain(User $user): bool
{
    DB::purge('rec');
    config(['mail.default' => 'array', 'queue.default' => 'sync']);
    Mail::purge('array');
    Mail::to('somebody@example.org')->queue((new SignInPausedMail($user->username, '12:00', $user->pgp_public_key, false))->forAccount($user->id));

    return count(Mail::mailer('array')->getSymfonyTransport()->messages()) === 1;
}

it('takes today\'s PGP key over where the backup holds another one, and never sends to the account unencrypted', function (bool $dryRun) {
    $swapped = account('swapped');
    $added = account('added');
    $gone = account('gone');
    $same = account('same');
    storeKey($swapped, 'armored-old', 'BBBB000000000000000000000000000000000002');
    storeKey($gone, 'armored-gone', 'AAAA000000000000000000000000000000000001');
    storeKey($same, 'armored-same', 'CCCC000000000000000000000000000000000003');
    takeBackup($this->live, $this->snapshot);
    storeKey($swapped, 'armored-new', 'DDDD000000000000000000000000000000000004');
    storeKey($added, 'armored-added', 'EEEE000000000000000000000000000000000005');
    storeKey($gone, null);
    // Written anew, the same key: another ciphertext, the same content.
    storeKey($same, 'armored-same', 'CCCC000000000000000000000000000000000003');

    $output = restoreOutput($dryRun ? ['--dry-run' => true] : []);

    expect($output)->toContain('replaced since the backup: #'.$swapped->id.' swapped (key of the backup: BBBB000000000000000000000000000000000002)')
        ->toContain('set up since the backup: #'.$added->id.' added'."\n")
        ->toContain('removed since the backup: #'.$gone->id.' gone (key of the backup: AAAA000000000000000000000000000000000001)')
        ->not->toContain('#'.$same->id.' same')->not->toContain('armored')->not->toContain('DDDD0000')->not->toContain('held back');
    DB::purge('rec');
    $keys = User::query()->findMany([$swapped->id, $added->id, $gone->id, $same->id])->pluck('pgp_public_key', 'username')->all();
    if ($dryRun) {
        expect($keys)->toEqual(['swapped' => 'armored-new', 'added' => 'armored-added', 'gone' => null, 'same' => 'armored-same']);

        return;
    }
    expect($keys)->toEqual(['swapped' => 'armored-new', 'added' => 'armored-added', 'gone' => null, 'same' => 'armored-same'])
        // Unchecked: the scheduler reads them again.
        ->and(User::query()->findOrFail($swapped->id)->pgp_key_facts)->toBeNull()
        ->and(WithoutKeyPolicy::current(app(Settings::class)))->toBe(WithoutKeyPolicy::SendPlain)
        ->and(AuditEntry::query()->where('action', 'database.restore')->sole()->context['pgp_taken_over'])->toBe([$swapped->id, $added->id])
        ->and(AuditEntry::query()->where('action', 'database.restore')->sole()->context['pgp_removed'])->toBe([$gone->id]);
})->with(['restore' => [false], 'preview' => [true]]);

it('holds mail back when today\'s key cannot be taken over, until a key is stored', function (string $why) {
    $user = account('private');
    storeKey($user, 'armored-old', 'ABAB000000000000000000000000000000000007');
    takeBackup($this->live, $this->snapshot);
    if ($why === 'unreadable') {
        DB::table('users')->where('id', $user->id)->update(['pgp_public_key' => 'no ciphertext', 'pgp_key_facts' => null]);
    } else {
        storeKey($user, 'armored-new', 'CDCD000000000000000000000000000000000008');
        $user->forceFill(['pgp_key_facts' => json_encode(['reason' => 'revoked', 'fingerprint' => null, 'expires_at' => null, 'encryption_key_id' => null])])->save();
    }

    $preview = restoreOutput(['--dry-run' => true]);
    $output = restoreOutput();

    foreach ([$preview, $output] as $text) {
        expect($text)->toContain('Unencrypted mail held back: #'.$user->id.' private')->toContain('Account page');
    }
    DB::purge('rec');
    $restored = User::query()->findOrFail($user->id);
    expect($restored->pgp_public_key)->toBeNull()
        ->and($restored->mail_held_at)->not->toBeNull()
        ->and(WithoutKeyPolicy::current(app(Settings::class)))->toBe(WithoutKeyPolicy::SendPlain)
        ->and(WithoutKeyPolicy::for(app(Settings::class), $user->id))->toBe(WithoutKeyPolicy::Withhold)
        ->and(AuditEntry::query()->where('action', 'database.restore')->sole()->context['mail_held'])->toBe([$user->id])
        ->and(mailsPlain($restored))->toBeFalse()
        // Somebody else is not concerned.
        ->and(mailsPlain(User::query()->findOrFail($this->operator->id)))->toBeTrue();

    storeKey($restored, 'armored-fresh');
    expect(User::query()->findOrFail($user->id)->mail_held_at)->toBeNull();
    storeKey(User::query()->findOrFail($user->id), null);
    expect(mailsPlain(User::query()->findOrFail($user->id)))->toBeTrue();
})->with(['unreadable', 'revoked']);

// Every way an account can differ today from a backup that holds a key for it (ADR-0034, rule 10): unless its owner
// gave the key up, it comes back with a key or with its unencrypted mail held back.
it('never brings an account back without its key and without holding its mail', function (string $today, ?string $key, bool $held) {
    $user = account('private');
    storeKey($user, 'armored-old', 'ABAB000000000000000000000000000000000007');
    takeBackup($this->live, $this->snapshot);
    $row = DB::table('users')->where('id', $user->id);
    match ($today) {
        'same', 'not compared' => null,
        'replaced' => storeKey($user, 'armored-new', 'CDCD000000000000000000000000000000000008'),
        'revoked' => $user->forceFill(['pgp_public_key' => 'armored-new', 'pgp_key_facts' => json_encode(['reason' => 'revoked', 'fingerprint' => null, 'expires_at' => null, 'encryption_key_id' => null])])->save(),
        'unreadable' => $row->update(['pgp_public_key' => 'no ciphertext', 'pgp_key_facts' => null]),
        'removed by its owner' => storeKey($user, null),
        'taken out by an earlier restore' => $row->update(['pgp_public_key' => null, 'pgp_key_facts' => null, 'mail_held_at' => now()]),
        'account removed' => $row->delete(),
        'number taken by another account' => $row->update(['created_at' => now()->addMinute(), 'pgp_public_key' => null, 'pgp_key_facts' => null]),
    };

    $output = restoreOutput($today === 'not compared' ? ['--without-comparison' => true] : []);

    DB::purge('rec');
    $restored = User::query()->findOrFail($user->id);
    expect($restored->pgp_public_key)->toBe($key)
        ->and($restored->mail_held_at !== null)->toBe($held)
        ->and(str_contains($output, 'Unencrypted mail held back: #'.$user->id.' private'))->toBe($held);
    if ($today !== 'removed by its owner') {
        expect($restored->pgp_public_key !== null || ! mailsPlain($restored))->toBeTrue();
    }
})->with([
    ['same', 'armored-old', false],
    ['not compared', 'armored-old', false],
    ['replaced', 'armored-new', false],
    ['revoked', null, true],
    ['unreadable', null, true],
    ['removed by its owner', null, false],
    ['taken out by an earlier restore', null, true],
    ['account removed', null, true],
    ['number taken by another account', null, true],
]);

it('holds mail back where the backup is from before PGP keys could be stored', function () {
    storeKey($this->operator, 'armored-new');
    olderBackup($this->snapshot, '2026_11_27_100000');
    $columns = array_flip(['id', 'username', 'display_name', 'password', 'created_at', 'updated_at']);
    foreach (DB::table('users')->get() as $row) {
        DB::connection('rec_old')->table('users')->insert(array_intersect_key((array) $row, $columns));
    }
    DB::purge('rec_old');
    waitUntilUnused($this->snapshot);

    $output = restoreOutput();

    expect($output)->toContain('Unencrypted mail held back: #'.$this->operator->id)
        ->and(DB::table('users')->value('mail_held_at'))->not->toBeNull()
        // The migrations that bring the columns still run afterwards.
        ->and(Artisan::call('migrate', ['--database' => 'rec', '--force' => true]))->toBe(0);
});

it('keeps an account held that is held today', function () {
    $user = account('private');
    storeKey($user, 'armored-old');
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->where('id', $user->id)->update(['pgp_public_key' => null, 'mail_held_at' => now()]);

    restoreOutput();

    DB::purge('rec');
    expect(User::query()->findOrFail($user->id)->only(['pgp_public_key', 'mail_held_at']))->sequence(
        fn ($key) => $key->toBeNull(),
        fn ($held) => $held->not->toBeNull(),
    );
});

it('takes the settings over into a backup from before there was a place for them', function () {
    $migration = '2026_11_26_100400_create_app_settings_table';
    $batch = DB::table('migrations')->where('migration', $migration)->value('batch');
    Schema::drop('app_settings');
    DB::table('migrations')->where('migration', $migration)->delete();
    takeBackup($this->live, $this->snapshot);
    (require database_path("migrations/{$migration}.php"))->up();
    DB::table('migrations')->insert(['migration' => $migration, 'batch' => $batch]);
    switched(WithoutKeyPolicy::SETTING, 'withhold');

    $output = restoreOutput();

    DB::purge('rec');
    expect($output)->toContain('Mail without a PGP key is withheld again')
        ->and(WithoutKeyPolicy::current(app(Settings::class)))->toBe(WithoutKeyPolicy::Withhold)
        // The next start runs the migration that was still pending, over the table that is there now.
        ->and(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(DB::table('migrations')->where('migration', $migration)->exists())->toBeTrue()
        ->and(WithoutKeyPolicy::current(app(Settings::class)))->toBe(WithoutKeyPolicy::Withhold);
});

it('withholds mail without a key again when it does so today', function (bool $today) {
    $user = account('private');
    storeKey($user, 'armored-private', 'ABAB000000000000000000000000000000000007');
    takeBackup($this->live, $this->snapshot);
    storeKey($user, null);
    if ($today) {
        switched(WithoutKeyPolicy::SETTING, 'withhold');
    }

    $output = restoreOutput();

    DB::purge('rec');
    expect(WithoutKeyPolicy::current(app(Settings::class)))->toBe($today ? WithoutKeyPolicy::Withhold : WithoutKeyPolicy::SendPlain)
        ->and(str_contains($output, 'Mail without a PGP key is withheld again'))->toBe($today);
})->with(['withheld today' => [true], 'sent today' => [false]]);

it('names the recovery with a passkey for an operator whose factor changed since the backup', function () {
    $second = account('second', operator: true);
    $plain = account('plain');
    DB::table('users')->whereIn('id', [$second->id, $plain->id])->update(['two_factor_secret' => 'sealed-old', 'two_factor_confirmed_at' => now()]);
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->whereIn('id', [$second->id, $plain->id])->update(['two_factor_secret' => 'sealed-new']);

    $output = restoreOutput();

    expect($output)->toContain('tesserarr:invite:recovery --id='.$second->id)
        ->toContain('with a new passkey, not with a password')
        ->not->toContain('tesserarr:invite:recovery --id='.$plain->id);
});

it('says that the PGP keys of the backup apply where nothing was compared', function (string $way, bool $withhold) {
    $with = account('keyed');
    storeKey($with, 'armored-old', 'ABAB000000000000000000000000000000000009');
    account('keyless');
    if ($withhold) {
        switched(WithoutKeyPolicy::SETTING, 'withhold');
    }
    takeBackup($this->live, $this->snapshot);
    // Another installation today, so there is nothing to compare with.
    DB::table('instance_identity')->update(['instance_uuid' => (string) Str::uuid()]);

    if ($way === 'by hand') {
        expect(Artisan::call('tesserarr:restore', ['--after-manual-restore' => true]))->toBe(0);
        $output = Artisan::output();
    } else {
        $output = restoreOutput(['--without-comparison' => true]);
    }

    expect($output)->toContain('PGP keys were not compared')
        ->toContain('with a key: 1, without: 2')
        ->toContain('mail.without_key: '.($withhold ? 'withhold' : 'send_plain'))
        ->not->toContain('armored-old');
    DB::purge('rec');
    $row = DB::table('users')->where('id', $with->id)->first();
    expect($row->pgp_public_key)->not->toBeNull()
        ->and($row->pgp_key_facts)->toBeNull()
        ->and(AuditEntry::query()->where('action', 'database.restore')->sole()->context['pgp_unchecked'])->toBe(1);
})->with(['without comparison', 'by hand'])->with([false, true]);

/** Stores a confirmed account address as EmailConfirmation does, or takes it out. */
function setAddress(User $user, ?string $address): void
{
    DB::table('account_email_claims')->where('user_id', $user->id)->delete();
    DB::table('users')->where('id', $user->id)->update([
        'email' => $address === null ? null : app(PiiEncrypter::class)->encrypt($address),
        'email_bidx' => $address === null ? null : BlindIndex::of($address),
        'email_confirmed_at' => $address === null ? null : now(),
    ]);
    if ($address !== null) {
        DB::table('account_email_claims')->insert(['bidx' => BlindIndex::of($address), 'user_id' => $user->id, 'kind' => 'confirmed']);
    }
}

function addressOf(User $user): ?string
{
    DB::purge('rec');

    return User::query()->findOrFail($user->id)->confirmedEmail();
}

it('keeps the account address of today, not the one of the backup, and says so without naming an address', function (bool $dryRun) {
    $replaced = account('replaced');
    $removed = account('removed');
    $gone = account('gone');
    $same = account('same');
    $left = account('left');
    $right = account('right');
    setAddress($replaced, 'old@example.invalid');
    setAddress($removed, 'released@example.invalid');
    setAddress($gone, 'gone@example.invalid');
    setAddress($same, 'same@example.invalid');
    setAddress($left, 'left@example.invalid');
    setAddress($right, 'right@example.invalid');
    takeBackup($this->live, $this->snapshot);
    setAddress($replaced, 'new@example.invalid');
    setAddress($removed, null);
    setAddress($gone, null);
    DB::table('users')->where('id', $gone->id)->delete();
    setAddress($left, null);
    setAddress($right, 'left@example.invalid');
    setAddress($left, 'right@example.invalid');

    $output = restoreOutput($dryRun ? ['--dry-run' => true] : []);

    expect($output)->toContain('Account address of today taken over: #'.$replaced->id.' replaced')
        ->toContain('Account address of the backup taken out, none is confirmed today: #'.$removed->id.' removed')
        ->toContain('Account address of the backup taken out, none is confirmed today: #'.$gone->id.' gone')
        ->toContain('Account address of today taken over: #'.$left->id.' left')
        ->toContain('Account address of today taken over: #'.$right->id.' right')
        ->not->toContain('#'.$same->id.' same')
        ->not->toContain('@example');
    if ($dryRun) {
        expect(addressOf($replaced))->toBe('new@example.invalid');

        return;
    }
    expect(addressOf($replaced))->toBe('new@example.invalid')
        ->and(addressOf($removed))->toBeNull()
        ->and(addressOf($gone))->toBeNull()
        ->and(addressOf($same))->toBe('same@example.invalid')
        ->and(addressOf($left))->toBe('right@example.invalid')
        ->and(addressOf($right))->toBe('left@example.invalid');
    // What signs in by an address and what mails a link to it goes by these two.
    $confirmation = app(EmailConfirmation::class);
    expect($confirmation->confirmedOwnerOf('old@example.invalid'))->toBeNull()
        ->and($confirmation->confirmedOwnerOf('released@example.invalid'))->toBeNull()
        ->and($confirmation->confirmedOwnerOf('new@example.invalid')?->id)->toBe($replaced->id)
        ->and($confirmation->confirmedOwnerOf('left@example.invalid')?->id)->toBe($right->id);
    $context = AuditEntry::query()->where('action', 'database.restore')->sole()->context;
    expect($context['address_taken_over'])->toEqualCanonicalizing([$replaced->id, $left->id, $right->id])
        ->and($context['address_removed'])->toEqualCanonicalizing([$removed->id, $gone->id])
        ->and(json_encode($context))->not->toContain('@example');
})->with(['restore' => [false], 'preview' => [true]]);

it('confirms no address it could not compare', function (string $way) {
    $user = account('somebody');
    setAddress($user, 'somebody@example.invalid');
    takeBackup($this->live, $this->snapshot);
    if ($way === 'unreadable today') {
        DB::table('users')->where('id', $user->id)->update(['email' => 'not a ciphertext']);
        $output = restoreOutput();
        expect($output)->toContain('Account address not confirmed any more, it could not be compared: #'.$user->id);
    } else {
        DB::table('instance_identity')->update(['instance_uuid' => (string) Str::uuid()]);
        $output = restoreOutput(['--without-comparison' => true]);
        expect($output)->toContain('Account addresses were not compared: 1 are not confirmed any more.');
    }

    expect($output)->not->toContain('@example')
        ->and(addressOf($user))->toBeNull()
        ->and(DB::table('account_email_claims')->where('user_id', $user->id)->count())->toBe(0);
})->with(['unreadable today', 'without comparison']);

// Before the addresses were confirmed, the column held the address as typed, and the migration that follows the
// restore would take a verified one for confirmed.
it('takes the address out of a backup from before addresses were confirmed', function () {
    $user = account('early');
    olderBackup($this->snapshot, '2026_11_27_100000');
    DB::connection('rec_old')->table('users')->insert([
        'id' => $user->id, 'username' => 'early', 'display_name' => 'Early', 'password' => 'hashed', 'email' => 'early@example.invalid',
        'email_verified_at' => now(), 'created_at' => $user->created_at, 'updated_at' => $user->updated_at,
    ]);
    DB::purge('rec_old');
    waitUntilUnused($this->snapshot);

    $output = restoreOutput();

    DB::purge('rec');
    expect($output)->toContain('#'.$user->id.' early')->not->toContain('@example')
        ->and(DB::table('users')->where('id', $user->id)->value('email'))->toBeNull();
});

// Ways to sign in a recovery switched off (ADR-0037): never on again through a restore.

/** A linked sign-in of $user, written as the application would. */
function linked(User $user, string $subject, array $with = []): int
{
    return (int) DB::table('identities')->insertGetId($with + [
        'user_id' => $user->id, 'method' => 'plex', 'provider_key' => 'plex', 'subject' => $subject, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function passkeyOf(User $user, string $credential, array $with = []): int
{
    return (int) DB::table('passkeys')->insertGetId($with + [
        'user_id' => $user->id, 'name' => $credential, 'credential_id' => $credential, 'credential' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function userRow(User $user): object
{
    DB::purge('rec');

    return DB::table('users')->where('id', $user->id)->first();
}

it('keeps switched off what is switched off today or in the backup', function () {
    $user = account('kim');
    $today = linked($user, 'today');
    $then = linked($user, 'then', ['disabled_at' => now()]);
    $fine = linked($user, 'fine');
    $key = passkeyOf($user, 'a2V5');
    // The one way left on is one the instance lets people use.
    DB::table('app_settings')->insert(['key' => 'login.plex.enabled', 'value' => 'true', 'updated_at' => now()]);
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->where('id', $user->id)->update(['password_disabled_at' => now()]);
    DB::table('identities')->where('id', $today)->update(['disabled_at' => now()]);
    DB::table('identities')->where('id', $then)->update(['disabled_at' => null]);
    DB::table('passkeys')->where('id', $key)->update(['disabled_at' => now()]);

    $output = restoreOutput();

    expect(userRow($user)->password_disabled_at)->not->toBeNull()
        ->and(DB::table('identities')->whereNotNull('disabled_at')->orderBy('id')->pluck('id')->all())->toBe([$today, $then])
        ->and(DB::table('identities')->where('id', $fine)->value('disabled_at'))->toBeNull()
        ->and(DB::table('passkeys')->value('disabled_at'))->not->toBeNull()
        ->and(userRow($user)->recovery_review_at)->not->toBeNull()
        ->and($output)->toContain('Sign-ins switched off again after a recovery: #'.$user->id.' kim (3)')
        ->not->toContain('no way to sign in left');
});

it('switches off what the account lost in a recovery after the backup, and says so where no way is left', function () {
    $user = account('kim');
    passkeyOf($user, 'aW50cnVkZXI');
    linked($user, 'old');
    takeBackup($this->live, $this->snapshot);
    // A recovery after the backup: a new password; what it switched off was removed since.
    DB::table('passkeys')->delete();
    DB::table('identities')->delete();
    DB::table('users')->where('id', $user->id)->update(['password' => 'the-new-hash', 'sign_ins_disabled_at' => now()]);

    $output = restoreOutput();

    expect(userRow($user)->password_disabled_at)->not->toBeNull()
        ->and(DB::table('passkeys')->value('disabled_at'))->not->toBeNull()
        ->and(DB::table('identities')->value('disabled_at'))->not->toBeNull()
        ->and(userRow($user)->sign_ins_disabled_at)->not->toBeNull()
        ->and($output)->toContain('#'.$user->id.' kim has no way to sign in left')
        ->toContain('tesserarr:invite:recovery --id='.$user->id)
        // Nothing comes back that stays switched off; the passkey does, as a second factor only.
        ->not->toContain('the old one works again')->not->toContain('unlinked since the backup')
        ->toContain('passkey "aW50cnVkZXI" removed since the backup: switched off for signing in');
});

it('leaves a way that was only removed since the backup, without a recovery', function () {
    $user = account('kim');
    linked($user, 'old');
    takeBackup($this->live, $this->snapshot);
    DB::table('identities')->delete();

    $output = restoreOutput();

    expect(DB::table('identities')->value('disabled_at'))->toBeNull()
        ->and($output)->toContain('unlinked since the backup')->not->toContain('switched off again after a recovery');
});

it('takes over a new way that still waits for the second factor', function () {
    $user = account('kim');
    $new = linked($user, 'new');
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->where('id', $user->id)->update(['recovery_pending' => json_encode(['way' => 'identity', 'id' => $new])]);

    restoreOutput();

    expect(json_decode((string) userRow($user)->recovery_pending, true))->toBe(['way' => 'identity', 'id' => $new])
        ->and(userRow($user)->password_disabled_at)->toBeNull();
});

it('says so where the backup does not hold the way that waits', function () {
    $user = account('kim');
    takeBackup($this->live, $this->snapshot);
    $new = linked($user, 'new');
    DB::table('users')->where('id', $user->id)->update(['recovery_pending' => json_encode(['way' => 'identity', 'id' => $new])]);

    $output = restoreOutput();

    expect(userRow($user)->recovery_pending)->toBeNull()
        ->and($output)->toContain('#'.$user->id.' kim was recovered after the backup was taken');
});

it('does not count a switched-off way as the way in of the last operator', function () {
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->where('id', $this->operator->id)->update(['password_disabled_at' => now()]);

    $output = restoreOutput();

    expect(userRow($this->operator)->password_disabled_at)->not->toBeNull()
        ->and($output)->toContain('no active operator can sign in')->toContain('tesserarr:invite:recovery --id='.$this->operator->id);
});

it('adds the columns to a backup from before ways could be switched off', function () {
    $user = account('kim');
    olderBackup($this->snapshot, '2026_12_31_200000');
    $columns = array_flip(['id', 'username', 'display_name', 'password', 'created_at', 'updated_at']);
    foreach (DB::table('users')->get() as $row) {
        DB::connection('rec_old')->table('users')->insert(array_intersect_key((array) $row, $columns));
    }
    DB::connection('rec_old')->table('instance_identity')->update(['instance_uuid' => DB::table('instance_identity')->value('instance_uuid')]);
    DB::purge('rec_old');
    waitUntilUnused($this->snapshot);
    DB::table('users')->where('id', $user->id)->update(['password_disabled_at' => now(), 'sign_ins_disabled_at' => now()]);

    restoreOutput();

    expect(userRow($user)->password_disabled_at)->not->toBeNull()
        ->and(Artisan::call('migrate', ['--database' => 'rec', '--force' => true]))->toBe(0);
});

/** An account with an old passkey and an old link, and a new link a recovery brought. */
function recoveredScene(): array
{
    $user = account('kim');

    return [$user, passkeyOf($user, 'b2xk'), linked($user, 'old')];
}

/** The switching off, as the application writes it: every way but the new one. */
function switchedOffNow(User $user, int $passkey, int $identity, ?CarbonInterface $at = null): void
{
    DB::table('users')->where('id', $user->id)->update(['password_disabled_at' => $at ?? now(), 'sign_ins_disabled_at' => $at ?? now(), 'recovery_pending' => null]);
    DB::table('passkeys')->where('id', $passkey)->update(['disabled_at' => $at ?? now()]);
    DB::table('identities')->where('id', $identity)->update(['disabled_at' => $at ?? now()]);
}

it('keeps the old ways off with a backup from before the link was redeemed or before the new way was proven', function (bool $redeemed) {
    [$user, $passkey, $old] = recoveredScene();
    $new = linked($user, 'new');
    if ($redeemed) {
        DB::table('users')->where('id', $user->id)->update(['recovery_pending' => json_encode(['way' => 'identity', 'id' => $new])]);
    } else {
        DB::table('identities')->where('id', $new)->delete();
    }
    takeBackup($this->live, $this->snapshot);
    if (! $redeemed) {
        linked($user, 'new');
    }
    switchedOffNow($user, $passkey, $old);
    // The holder removed the old passkey and the password.
    DB::table('passkeys')->delete();
    DB::table('users')->where('id', $user->id)->update(['password' => null, 'password_disabled_at' => null]);

    restoreOutput();

    expect(userRow($user)->password_disabled_at)->not->toBeNull()
        ->and(userRow($user)->sign_ins_disabled_at)->not->toBeNull()
        ->and(userRow($user)->recovery_pending)->toBeNull()
        ->and(DB::table('passkeys')->value('disabled_at'))->not->toBeNull()
        ->and(DB::table('identities')->where('id', $old)->value('disabled_at'))->not->toBeNull();
})->with(['before the redemption' => [false], 'between redemption and proof' => [true]]);

it('leaves a way removed since a backup that was taken after the switching off', function () {
    [$user, $passkey, $old] = recoveredScene();
    $fine = linked($user, 'fine');
    switchedOffNow($user, $passkey, $old, now()->subHour());
    takeBackup($this->live, $this->snapshot);
    DB::table('identities')->where('id', $fine)->delete();

    $output = restoreOutput();

    expect(DB::table('identities')->where('id', $fine)->value('disabled_at'))->toBeNull()
        ->and(DB::table('identities')->where('id', $old)->value('disabled_at'))->not->toBeNull()
        ->and($output)->toContain('unlinked since the backup');
});

it('keeps off what the backup holds as off although it was allowed again, and says so', function () {
    [$user, $passkey, $old] = recoveredScene();
    switchedOffNow($user, $passkey, $old, now()->subHour());
    takeBackup($this->live, $this->snapshot);
    DB::table('users')->where('id', $user->id)->update(['password_disabled_at' => null]);
    DB::table('passkeys')->update(['disabled_at' => null]);
    DB::table('identities')->update(['disabled_at' => null]);

    $output = restoreOutput();

    expect(userRow($user)->password_disabled_at)->not->toBeNull()
        ->and(DB::table('passkeys')->value('disabled_at'))->not->toBeNull()
        ->and($output)->toContain('allowed again since the backup, switched off as the backup holds them: #'.$user->id.' kim (3)')
        ->toContain('#'.$user->id.' kim has no way to sign in left');
});

it('keeps the password off where the backup is from before the sign-in identities', function () {
    $user = account('kim');
    olderBackup($this->snapshot, '2026_11_26_100200');
    $columns = array_flip(['id', 'username', 'display_name', 'password', 'created_at', 'updated_at']);
    foreach (DB::table('users')->get() as $row) {
        DB::connection('rec_old')->table('users')->insert(array_intersect_key((array) $row, $columns));
    }
    DB::purge('rec_old');
    waitUntilUnused($this->snapshot);
    DB::table('users')->where('id', $user->id)->update(['password_disabled_at' => now(), 'sign_ins_disabled_at' => now()]);

    restoreOutput();

    expect(userRow($user)->password_disabled_at)->not->toBeNull()
        ->and(Artisan::call('migrate', ['--database' => 'rec', '--force' => true]))->toBe(0)
        ->and(Schema::connection('rec')->hasColumn('identities', 'disabled_at'))->toBeTrue();
});
