<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\MailDeliveryFailed;
use App\Mail\Transport\SmtpTooSlow;
use App\Runtime\InstanceRole;
use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use App\Support\SelfTest\Checks\ReverbCheck;
use App\Support\SelfTest\Heartbeat;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| tesserarr:selftest and tesserarr:health (task 23). The checks run for real
| against the test database; what a test changes is the one input of the check
| under test (a heartbeat, a configured value), and the answer is read from
| the JSON report: the id of the check and its code, not prose.
*/

beforeEach(function () {
    $this->pgsql = config('database.connections.pgsql');
});

afterEach(function () {
    config(['database.connections.pgsql' => $this->pgsql]);
    DB::purge('pgsql');
});

function selftestReport(array $options = []): array
{
    $exit = Artisan::call('tesserarr:selftest', ['--json' => true] + $options);
    $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    return ['exit' => $exit] + $report;
}

/** @return array{status: string, code: string} */
function checkOf(array $report, string $id): array
{
    foreach ($report['checks'] as $check) {
        if ($check['id'] === $id) {
            return $check;
        }
    }
    throw new RuntimeException("no check {$id}");
}

function healthyHeartbeats(): void
{
    config(['queue.default' => 'database']);
    $beat = app(Heartbeat::class);
    $beat->beat('scheduler');
    $beat->beatWorker('database');
}

it('fails selftest when the scheduler has not run for 2 minutes', function () {
    healthyHeartbeats();
    $this->travel(121)->seconds();
    app(Heartbeat::class)->beatWorker('database');

    $report = selftestReport();

    expect(checkOf($report, 'scheduler'))->toMatchArray(['status' => 'fail', 'code' => 'stale'])
        ->and($report['status'])->toBe('fail')
        ->and($report['exit'])->toBe(1);
});

it('accepts a scheduler heartbeat just under 2 minutes old', function () {
    healthyHeartbeats();
    $this->travel(119)->seconds();
    app(Heartbeat::class)->beatWorker('database');

    expect(checkOf(selftestReport(), 'scheduler'))->toMatchArray(['status' => 'ok']);
});

it('fails when the scheduler never reported', function () {
    config(['queue.default' => 'database']);
    Cache::flush();

    expect(checkOf(selftestReport(), 'scheduler'))->toMatchArray(['status' => 'fail', 'code' => 'never']);
});

it('fails when the queue worker has not looped for 2 minutes', function () {
    healthyHeartbeats();
    $this->travel(125)->seconds();
    app(Heartbeat::class)->beat('scheduler');

    expect(checkOf(selftestReport(), 'worker'))->toMatchArray(['status' => 'fail', 'code' => 'stale']);
});

it('warns about mail that stopped for good, with their number and reasons and nothing of the recipients', function () {
    healthyHeartbeats();
    foreach (['submission_unknown', 'submission_unknown', 'draft_not_removed:forbiddenToSend'] as $failure) {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'App\\Mail\\MailDeliveryFailed: Mail delivery failed (Strausmann\\JmapClient\\JmapTransportException:'.$failure.', code 0); the transport message is withheld because it may name the recipient. in /app/x.php:1',
        ]);
    }
    // A job of another kind, and a mail failure without a reason of the JMAP client, count as what they are.
    DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'RuntimeException: boom']);
    DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'App\\Mail\\MailDeliveryFailed: Mail delivery failed (Symfony\\Component\\Mailer\\Exception\\TransportException, code 0); x']);

    $check = checkOf(selftestReport(), 'worker');

    expect($check)->toMatchArray(['status' => 'warn', 'code' => 'mail_failed', 'params' => ['count' => 4, 'reasons' => 'delivery, draft_not_removed, submission_unknown']])
        ->and($check['message'])->toContain('4')->toContain('submission_unknown')->not->toContain('@');
});

it('names an SMTP delivery that was given up for time from the stored failure', function () {
    healthyHeartbeats();
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}',
        'exception' => (string) MailDeliveryFailed::from(new SmtpTooSlow),
    ]);

    expect(checkOf(selftestReport(), 'worker'))->toMatchArray(['status' => 'warn', 'code' => 'mail_failed', 'params' => ['count' => 1, 'reasons' => 'smtp_timeout']]);
});

it('counts the mail that the queue ended for having been tried too often, and forgets the old', function () {
    healthyHeartbeats();
    $row = fn (string $exception, string $payload, string $failedAt) => DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => $payload, 'exception' => $exception, 'failed_at' => $failedAt,
    ]);
    $mail = '{"displayName":"Illuminate\\\\Mail\\\\SendQueuedMailable","job":"x"}';
    $row('Illuminate\\Queue\\MaxAttemptsExceededException: Illuminate\\Mail\\SendQueuedMailable has been attempted too many times.', $mail, now()->subDay()->toDateTimeString());
    // Not a mail job, and a mail failure from before the window: neither is counted.
    $row('Illuminate\\Queue\\MaxAttemptsExceededException: App\\Jobs\\Other has been attempted too many times.', '{"displayName":"App\\\\Jobs\\\\Other"}', now()->subDay()->toDateTimeString());
    $row('App\\Mail\\MailDeliveryFailed: Mail delivery failed (Strausmann\\JmapClient\\JmapTransportException:submission_unknown, code 0); x', $mail, now()->subDays(8)->toDateTimeString());

    expect(checkOf(selftestReport(), 'worker'))->toMatchArray(['status' => 'warn', 'code' => 'mail_failed', 'params' => ['count' => 1, 'reasons' => 'max_attempts']]);

    // `artisan queue:forget <id>` removes it from the warning.
    DB::table('failed_jobs')->where('exception', 'like', '%MaxAttempts%SendQueuedMailable%')->delete();
    expect(checkOf(selftestReport(), 'worker'))->toMatchArray(['status' => 'ok']);
});

it('does not fail when the failed jobs cannot be read', function () {
    healthyHeartbeats();
    config(['queue.failed.table' => 'no_such_table']);

    expect(checkOf(selftestReport(), 'worker'))->toMatchArray(['status' => 'ok', 'code' => 'ok']);
});

it('does not read failed jobs when none are kept', function () {
    healthyHeartbeats();
    config(['queue.failed.driver' => 'null']);

    expect(checkOf(selftestReport(), 'worker'))->toMatchArray(['status' => 'ok', 'code' => 'ok']);
});

it('is in order when no mail stopped', function () {
    healthyHeartbeats();

    expect(checkOf(selftestReport(), 'worker'))->toMatchArray(['status' => 'ok', 'code' => 'ok']);
});

it('warns that a synchronous queue has no worker to check', function () {
    config(['queue.default' => 'sync']);

    expect(checkOf(selftestReport(), 'worker'))->toMatchArray(['status' => 'warn', 'code' => 'sync']);
});

it('flags a relying-party id that does not match APP_URL', function () {
    healthyHeartbeats();
    config(['app.url' => 'https://tesserarr.example.org', 'passkeys.relying_party_id' => 'other.example.net']);

    $report = selftestReport();

    expect(checkOf($report, 'relying_party'))->toMatchArray(['status' => 'fail', 'code' => 'mismatch'])
        ->and($report['exit'])->toBe(1);
});

it('accepts a relying-party id that is the host or a parent domain of APP_URL', function (string $url, string $rpId) {
    config(['app.url' => $url, 'passkeys.relying_party_id' => $rpId, 'passkeys.allowed_origins' => [$url]]);

    expect(checkOf(selftestReport(), 'relying_party'))->toMatchArray(['status' => 'ok']);
})->with([
    'same host' => ['https://tesserarr.example.org', 'tesserarr.example.org'],
    'parent domain' => ['https://tesserarr.example.org', 'example.org'],
    'localhost' => ['http://localhost:8000', 'localhost'],
]);

it('does not take a lookalike suffix for a parent domain', function () {
    config(['app.url' => 'https://tesserarr.badexample.org', 'passkeys.relying_party_id' => 'example.org']);

    expect(checkOf(selftestReport(), 'relying_party')['status'])->toBe('fail');
});

it('flags an allowed origin outside the relying-party id', function () {
    config([
        'app.url' => 'https://tesserarr.example.org',
        'passkeys.relying_party_id' => 'tesserarr.example.org',
        'passkeys.allowed_origins' => ['https://tesserarr.example.org', 'https://elsewhere.example.net'],
    ]);

    expect(checkOf(selftestReport(), 'relying_party'))->toMatchArray(['status' => 'fail', 'code' => 'origin_mismatch']);
});

it('warns when the sign-in timebox is not longer than one bcrypt hash plus 50 ms', function () {
    config(['auth.timebox_duration' => 1 * 1000]);

    expect(checkOf(selftestReport(), 'timebox'))->toMatchArray(['status' => 'warn', 'code' => 'too_short']);
});

it('accepts a timebox well above the measured bcrypt time', function () {
    config(['auth.timebox_duration' => 60_000 * 1000]);

    expect(checkOf(selftestReport(), 'timebox'))->toMatchArray(['status' => 'ok']);
});

it('exits 0 when only warnings remain', function () {
    healthyHeartbeats();
    config(['auth.timebox_duration' => 1000, 'broadcasting.connections.reverb.key' => null]);

    $report = selftestReport();

    expect($report['status'])->toBe('warn')->and($report['exit'])->toBe(0);
});

it('reports a missing or unusable app key', function (?string $key, string $code) {
    config(['app.key' => $key]);

    expect(checkOf(selftestReport(), 'app_key'))->toMatchArray(['status' => 'fail', 'code' => $code]);
})->with([
    'missing' => [null, 'missing'],
    'wrong length' => ['base64:'.'AAAA', 'invalid'],
]);

it('flags a storage directory that cannot be written', function () {
    config(['tesserarr.selftest.writable_paths' => [storage_path('does-not-exist-'.bin2hex(random_bytes(3)))]]);

    expect(checkOf(selftestReport(), 'storage'))->toMatchArray(['status' => 'fail', 'code' => 'not_writable']);
});

it('reports pending migrations as a failure', function () {
    $dir = sys_get_temp_dir().'/tesserarr-selftest-migrations-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/2099_01_01_000000_selftest_probe.php', "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nreturn new class extends Migration { public function up(): void {} };\n");
    app('migrator')->path($dir);

    $check = checkOf(selftestReport(), 'migrations');
    unlink($dir.'/2099_01_01_000000_selftest_probe.php');
    rmdir($dir);

    expect($check)->toMatchArray(['status' => 'fail', 'code' => 'pending']);
});

it('still sees a pending application migration when another migration directory is registered', function () {
    $dir = sys_get_temp_dir().'/tesserarr-selftest-migrations-'.bin2hex(random_bytes(4));
    mkdir($dir);
    app('migrator')->path($dir);
    $name = DB::table('migrations')->orderByDesc('id')->value('migration');
    DB::table('migrations')->where('migration', $name)->delete();

    $check = checkOf(selftestReport(), 'migrations');
    rmdir($dir);

    expect($check)->toMatchArray(['status' => 'fail', 'code' => 'pending', 'params' => ['count' => 1]]);
});

it('reports Reverb as unreachable when nothing listens and as reachable when something does', function () {
    config([
        'broadcasting.connections.reverb.key' => 'k',
        'broadcasting.connections.reverb.options.host' => '127.0.0.1',
    ]);
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);

    config(['broadcasting.connections.reverb.options.port' => $port]);
    $up = checkOf(selftestReport(), 'reverb');

    fclose($server);
    $down = checkOf(selftestReport(), 'reverb');

    expect($up)->toMatchArray(['status' => 'ok'])
        ->and($down)->toMatchArray(['status' => 'fail', 'code' => 'unreachable']);
});

it('reports a Reverb key the web server would not forward', function (string $key, string $code) {
    config([
        'broadcasting.connections.reverb.key' => $key,
        'broadcasting.connections.reverb.options.host' => '127.0.0.1',
        'broadcasting.connections.reverb.options.port' => closedLocalPort(),
    ]);

    expect(checkOf(selftestReport(), 'reverb'))->toMatchArray(['status' => 'fail', 'code' => $code]);
})->with([
    'hex' => ['0123456789abcdef', 'unreachable'],
    'plus and equals' => ['a+b=c', 'unreachable'],
    'a slash' => ['ab/cd', 'key_characters'],
    'a percent sign' => ['ab%2Fcd', 'key_characters'],
    'a space' => ['ab cd', 'key_characters'],
    'a dot first' => ['..', 'key_characters'],
]);

it('forwards in the web server exactly the keys the self-test accepts', function () {
    $caddyfile = (string) file_get_contents(base_path('docker/Caddyfile'));

    expect(substr_count($caddyfile, '^/app/'.ReverbCheck::KEY_PATTERN.'(\?.*)?$'))->toBe(2);
});

it('prints no address, path, key or driver message in any check', function () {
    config([
        'database.connections.pgsql.host' => '127.0.0.1',
        'database.connections.pgsql.port' => closedLocalPort(),
        'broadcasting.connections.reverb.key' => 'k',
        'broadcasting.connections.reverb.options.host' => 'reverb.internal.example',
    ]);
    DB::purge('pgsql');

    Artisan::call('tesserarr:selftest', ['--json' => true]);
    $output = Artisan::output();

    expect($output)->not->toContain('127.0.0.1')->not->toContain('reverb.internal.example')
        ->not->toContain(base_path())->not->toContain((string) config('app.key'));
});

it('prints a readable table without --json', function () {
    healthyHeartbeats();

    $this->artisan('tesserarr:selftest')->expectsOutputToContain('scheduler')->run();
});

it('refuses to run on a satellite', function () {
    $this->app->instance(InstanceRole::class, InstanceRole::Satellite);

    $this->artisan('tesserarr:selftest')->expectsOutputToContain('central')->assertExitCode(2);
});

it('answers health with ok and exit 0 when the checks of the role pass', function () {
    healthyHeartbeats();

    $this->artisan('tesserarr:health', ['--role' => 'scheduler'])->expectsOutput('ok')->assertSuccessful();
});

it('answers health with the failed check and exit 1 for the scheduler role when it is silent', function () {
    config(['queue.default' => 'database']);
    Cache::flush();

    $this->artisan('tesserarr:health', ['--role' => 'scheduler'])->expectsOutput('fail: scheduler')->assertFailed();
});

it('refuses an unknown role for health', function () {
    $this->artisan('tesserarr:health', ['--role' => 'nonsense'])->assertExitCode(2);
});

it('turns a check that throws into a failure of that check without showing what it threw', function () {
    $this->app->bind(ReverbCheck::class, fn () => new class implements Check
    {
        public function id(): string
        {
            return 'reverb';
        }

        public function run(): CheckResult
        {
            throw new RuntimeException('connect to secret-host.example failed');
        }
    });

    Artisan::call('tesserarr:selftest', ['--json' => true]);
    $output = Artisan::output();
    $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

    expect(checkOf($report, 'reverb'))->toMatchArray(['status' => 'fail', 'code' => 'error'])
        ->and($output)->not->toContain('secret-host');
});

it('refuses health on a satellite', function () {
    $this->app->instance(InstanceRole::class, InstanceRole::Satellite);

    $this->artisan('tesserarr:health')->assertExitCode(2);
});

it('checks only what the role stands or falls with', function () {
    config(['queue.default' => 'database']);
    Cache::flush();

    // The worker is silent, but a scheduler container does not depend on it.
    app(Heartbeat::class)->beat('scheduler');
    $this->artisan('tesserarr:health', ['--role' => 'scheduler'])->expectsOutput('ok')->assertSuccessful();
    $this->artisan('tesserarr:health', ['--role' => 'worker'])->expectsOutput('fail: worker')->assertFailed();
});
