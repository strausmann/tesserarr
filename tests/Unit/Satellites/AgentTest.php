<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Satellites\Agent\Agent;
use App\Satellites\Agent\AgentSettings;
use App\Satellites\Agent\Backoff;
use App\Satellites\Agent\CentralClient;
use App\Satellites\Agent\HealthFile;
use App\Satellites\Agent\JobRunner;
use App\Satellites\Agent\LocalRoots;
use App\Satellites\Agent\SatelliteMisconfigured;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Psr\Log\AbstractLogger;

/*
| The satellite's loop (task 18, N13) against a scripted central instance and a
| virtual clock: nothing waits for real, and every wait the agent asks for is
| recorded. The agent reads no database; the application is booted only for the
| HTTP client.
*/

const CENTRAL = 'https://central.example.org';

/** A logger that keeps what it was told, with the level. */
function recordingLogger(): object
{
    return new class extends AbstractLogger
    {
        /** @var list<array{string, string, array<string, mixed>}> */
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = [(string) $level, (string) $message, $context];
        }

        /** @return list<string> */
        public function messages(): array
        {
            return array_map(fn (array $r) => $r[1], $this->records);
        }
    };
}

function settingsFor(array $override = []): AgentSettings
{
    return AgentSettings::fromConfig([
        'central_url' => CENTRAL,
        'token' => 'tsr_token-for-tests',
        'roots' => 'tv=/srv/tv',
        'health_file' => sys_get_temp_dir().'/t18-health-'.getmypid(),
        ...$override,
    ]);
}

/**
 * An agent on a virtual clock. `$central` answers by path with the next status of
 * its script (`[path => [status, …]]`, the last one repeats); `$until` stops the
 * agent after that many waits.
 *
 * @param  array<string, list<int|array{int, array<string, mixed>}>>  $script
 * @return array{agent: Agent, waits: ArrayObject<int, float>, log: object, calls: ArrayObject<int, array{float, string, int}>, health: string, healthSeen: ArrayObject<int, bool>, http: Factory}
 */
function scriptedAgent(array $script, int $until, ?AgentSettings $settings = null): array
{
    $settings ??= settingsFor();
    $now = new ArrayObject(['t' => 0.0]);
    $waits = new ArrayObject;
    $calls = new ArrayObject;
    $healthSeen = new ArrayObject;
    $position = [];
    $agent = null;

    // A factory of its own: Http::fake() of the facade adds up, and a second agent would answer by the first script.
    $http = new Factory;
    $http->preventStrayRequests();
    $http->fake(function (Request $request) use ($script, &$position, $now, $calls) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $key = preg_replace('#/jobs/\d+/result$#', '/jobs/{id}/result', (string) $path);
        $steps = $script[$key] ?? throw new RuntimeException("unscripted call {$key}");
        $i = $position[$key] = ($position[$key] ?? -1) + 1;
        $step = $steps[min($i, count($steps) - 1)];
        [$status, $json] = is_array($step) ? $step : [$step, null];
        $calls[] = [$now['t'], $key, $status];

        if ($status === 0) {
            throw new ConnectionException('cURL error 28: timed out');
        }

        return Http::response($json, $status);
    });

    $log = recordingLogger();
    $version = '0.1.0-test';
    $agent = new Agent(
        new CentralClient($http, $settings, $version),
        new JobRunner($settings->roots, $version),
        $settings->roots,
        new HealthFile($settings->healthFile),
        $log,
        $version,
        clock: fn (): float => $now['t'],
        sleep: function (float $seconds) use ($now, $waits, $healthSeen, $settings, &$agent, $until): void {
            $waits[] = $seconds;
            $healthSeen[] = file_exists($settings->healthFile);
            $now['t'] += $seconds;
            if (count($waits) >= $until) {
                $agent->stop();
            }
        },
        // 0.5 is the middle of the jitter range: the base wait itself.
        random: fn (): float => 0.5,
    );

    return ['agent' => $agent, 'waits' => $waits, 'log' => $log, 'calls' => $calls, 'health' => $settings->healthFile, 'healthSeen' => $healthSeen, 'http' => $http];
}

afterEach(function () {
    @unlink(sys_get_temp_dir().'/t18-health-'.getmypid());
});

// --- Backoff ---------------------------------------------------------------

it('backs off exponentially from 1 to 60 seconds with ±25% jitter and resets after success', function () {
    // Without jitter (the middle of the range): 1, 2, 4, … and the cap.
    $waits = array_map(fn (int $attempt) => Backoff::next($attempt, fn () => 0.5), range(1, 9));
    expect($waits)->toBe([1, 2, 4, 8, 16, 32, 60, 60, 60]);

    // The jitter spreads the base wait over ±25 %: attempt 4 waits 8 s ± 2 s.
    expect(Backoff::next(4, fn () => 0.0))->toBe(6)
        ->and(Backoff::next(4, fn () => 1.0))->toBe(10)
        ->and(Backoff::next(5, fn () => 0.0))->toBe(12)
        ->and(Backoff::next(5, fn () => 1.0))->toBe(20);

    // Never above 60 s, whatever the jitter; never below 1 s.
    expect(Backoff::next(7, fn () => 1.0))->toBe(60)
        ->and(Backoff::next(7, fn () => 0.0))->toBe(45)
        ->and(Backoff::next(1, fn () => 0.0))->toBeGreaterThanOrEqual(1)
        ->and(Backoff::next(0, fn () => 0.5))->toBe(1);

    // The real random source stays inside the band.
    foreach (range(1, 50) as $_) {
        expect(Backoff::next(4))->toBeBetween(6, 10);
    }

    // The agent starts at 1 s again after one answered heartbeat.
    $t = scriptedAgent([
        '/api/v1/satellite/heartbeat' => [500, 500, 204, 500, 204],
        '/api/v1/satellite/jobs/claim' => [204],
    ], until: 9);
    $t['agent']->run();

    expect($t['waits']->getArrayCopy())->toEqual([1.0, 2.0, 5.0, 5.0, 5.0, 5.0, 5.0, 5.0, 1.0]);
});

it('waits 15 minutes after a 401 instead of retrying quickly', function (int $status) {
    $t = scriptedAgent([
        '/api/v1/satellite/heartbeat' => [$status],
        '/api/v1/satellite/jobs/claim' => [204],
    ], until: 2);
    $t['agent']->run();

    $heartbeats = array_values(array_filter($t['calls']->getArrayCopy(), fn (array $c) => str_ends_with($c[1], '/heartbeat')));

    // One call, then nothing for 15 minutes, then the next one.
    expect($t['waits'][0])->toBe(900.0)
        ->and($heartbeats[0][0])->toBe(0.0)
        ->and($heartbeats[1][0])->toBe(900.0)
        ->and($t['log']->messages())->toContain('satellite_unauthorized')
        ->and(array_filter($t['calls']->getArrayCopy(), fn (array $c) => str_ends_with($c[1], '/claim')))->toBeEmpty();
})->with([401, 403]);

it('answers 426 with "outdated" and waits 15 minutes', function () {
    $t = scriptedAgent([
        '/api/v1/satellite/heartbeat' => [[426, ['supported' => [2]]]],
        '/api/v1/satellite/jobs/claim' => [204],
    ], until: 1);
    $t['agent']->run();

    expect($t['waits'][0])->toBe(900.0)
        ->and($t['log']->messages())->toContain('satellite_outdated')
        ->and(file_exists($t['health']))->toBeFalse();
});

it('keeps asking in short steps while the central instance is down', function () {
    $t = scriptedAgent(['/api/v1/satellite/heartbeat' => [0, 503, 0, 502]], until: 4);
    $t['agent']->run();

    expect($t['waits']->getArrayCopy())->toEqual([1.0, 2.0, 4.0, 8.0]);
});

it('honours Retry-After of a 429 up to the long wait', function () {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => '120'])]);
    $now = 0.0;
    $waits = [];
    $log = recordingLogger();
    $settings = settingsFor();
    $agent = null;
    $agent = new Agent(
        new CentralClient(app(Factory::class), $settings, 'v'),
        new JobRunner($settings->roots, 'v'),
        $settings->roots,
        new HealthFile($settings->healthFile),
        $log,
        'v',
        clock: function () use (&$now): float {
            return $now;
        },
        sleep: function (float $s) use (&$now, &$waits, &$agent): void {
            $waits[] = $s;
            $now += $s;
            $agent->stop();
        },
        random: fn () => 0.5,
    );
    $agent->run();

    expect($waits)->toEqual([120.0]);
});

// --- the health file -------------------------------------------------------

it('writes the health file after a heartbeat and removes it after a failed one', function () {
    // Heartbeats at 0 s, 30 s, … ; the eighth answers 500. The file is looked at at every wait.
    $t = scriptedAgent([
        '/api/v1/satellite/heartbeat' => [204, 204, 500],
        '/api/v1/satellite/jobs/claim' => [204],
    ], until: 14);
    $t['agent']->run();

    $beats = array_values(array_filter($t['calls']->getArrayCopy(), fn (array $c) => str_ends_with($c[1], '/heartbeat')));
    expect(array_map(fn (array $c) => $c[2], array_slice($beats, 0, 3)))->toBe([204, 204, 500]);

    // At 0 s the heartbeat was answered: the first wait sees the file. The third heartbeat (60 s) failed: the wait after it does not.
    $failedAt = (int) array_search(true, array_map(fn (array $c) => $c[2] === 500, $beats), true);
    expect($t['healthSeen'][0])->toBeTrue('after an answered heartbeat')
        ->and($t['healthSeen'][array_key_last($t['healthSeen']->getArrayCopy())])->toBeFalse('after a failed heartbeat')
        ->and($failedAt)->toBe(2);
});

it('removes the health file when it stops', function () {
    $t = scriptedAgent(['/api/v1/satellite/heartbeat' => [204], '/api/v1/satellite/jobs/claim' => [204]], until: 1);
    $t['agent']->run();

    expect($t['healthSeen'][0])->toBeTrue()
        ->and(file_exists($t['health']))->toBeFalse();
});

// --- jobs ------------------------------------------------------------------

it('runs a job it is given and sends the result once', function () {
    $t = scriptedAgent([
        '/api/v1/satellite/heartbeat' => [204],
        '/api/v1/satellite/jobs/claim' => [[200, ['id' => 7, 'type' => 'probe', 'payload' => []]], 204],
        '/api/v1/satellite/jobs/{id}/result' => [204],
    ], until: 2);
    $t['agent']->run();

    $t['http']->assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/v1/satellite/jobs/7/result')
        && $r['status'] === 'done'
        && $r['result']['ok'] === true
        && $r['result']['roots'] === ['tv']);
    $t['http']->assertSentCount(4);
});

it('sends a result again after a failed attempt, before it asks for another job', function () {
    $t = scriptedAgent([
        '/api/v1/satellite/heartbeat' => [204],
        '/api/v1/satellite/jobs/claim' => [[200, ['id' => 9, 'type' => 'probe', 'payload' => []]], 204],
        '/api/v1/satellite/jobs/{id}/result' => [503, 204],
    ], until: 3);
    $t['agent']->run();

    $paths = array_map(fn (array $c) => $c[1], $t['calls']->getArrayCopy());
    $calls = array_values(array_filter($paths, fn (string $p) => $p !== '/api/v1/satellite/heartbeat'));

    // The claim, the result that fails, the same result again; only then the next claim.
    expect(array_slice($calls, 0, 4))->toBe([
        '/api/v1/satellite/jobs/claim',
        '/api/v1/satellite/jobs/{id}/result',
        '/api/v1/satellite/jobs/{id}/result',
        '/api/v1/satellite/jobs/claim',
    ]);
});

it('drops a result the central instance no longer wants', function (int $status) {
    $t = scriptedAgent([
        '/api/v1/satellite/heartbeat' => [204],
        '/api/v1/satellite/jobs/claim' => [[200, ['id' => 11, 'type' => 'probe', 'payload' => []]], 204],
        '/api/v1/satellite/jobs/{id}/result' => [$status],
    ], until: 3);
    $t['agent']->run();

    $results = array_filter($t['calls']->getArrayCopy(), fn (array $c) => str_contains($c[1], '/result'));
    expect($results)->toHaveCount(1)
        ->and($t['log']->messages())->toContain('satellite_result_dropped');
})->with([404, 409]);

it('names the jobs it holds and has finished in its heartbeat', function () {
    $t = scriptedAgent([
        '/api/v1/satellite/heartbeat' => [204],
        '/api/v1/satellite/jobs/claim' => [[200, ['id' => 5, 'type' => 'probe', 'payload' => []]], 204],
        '/api/v1/satellite/jobs/{id}/result' => [204],
    ], until: 7);
    $t['agent']->run();

    $beats = [];
    $t['http']->assertSent(function (Request $r) use (&$beats) {
        if (str_ends_with($r->url(), '/heartbeat')) {
            $beats[] = $r->data();
        }

        return true;
    });

    expect($beats[0])->toMatchArray(['version' => '0.1.0-test', 'protocol' => 1, 'capabilities' => ['probe', 'index_scan'], 'roots' => ['tv'], 'finished_job_ids' => []]);
});

it('exits 0 after one heartbeat and one fetch, and 1 when the central instance does not answer', function () {
    $ok = scriptedAgent(['/api/v1/satellite/heartbeat' => [204], '/api/v1/satellite/jobs/claim' => [204]], until: 99);
    expect($ok['agent']->run(once: true))->toBe(0)
        ->and($ok['waits'])->toHaveCount(0);

    // Http::fake is global: the second script replaces the first.
    $failing = scriptedAgent(['/api/v1/satellite/heartbeat' => [500]], until: 99);
    expect($failing['agent']->run(once: true))->toBe(1);
});

// --- the connection --------------------------------------------------------

it('sends the token only in the Authorization header, checks certificates and follows no redirect', function () {
    $client = new CentralClient(app(Factory::class), settingsFor(), '0.1.0');
    $options = $client->request()->getOptions();

    expect($options['verify'])->toBeTrue()
        ->and($options['connect_timeout'])->toBe(5)
        ->and($options['timeout'])->toBe(15)
        ->and($options['allow_redirects'])->toBeFalse();

    Http::fake(['*' => Http::response('', 204)]);
    $client->heartbeat(['protocol' => 1]);

    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer tsr_token-for-tests')
        && ! str_contains($r->url(), 'tsr_token')
        && ! str_contains($r->body(), 'tsr_token')
        && $r->url() === CENTRAL.'/api/v1/satellite/heartbeat');
});

it('trusts an own CA only through the CA file, never by switching checking off', function () {
    $ca = tempnam(sys_get_temp_dir(), 't18-ca');
    file_put_contents($ca, "-----BEGIN CERTIFICATE-----\n-----END CERTIFICATE-----\n");
    $client = new CentralClient(app(Factory::class), settingsFor(['ca_file' => $ca]), '0.1.0');

    expect($client->request()->getOptions()['verify'])->toBe($ca);
    unlink($ca);

    expect(fn () => settingsFor(['ca_file' => '/nonexistent/ca.pem']))->toThrow(SatelliteMisconfigured::class);
});

it('reads the token from TESSERARR_SATELLITE_TOKEN_FILE', function () {
    $file = tempnam(sys_get_temp_dir(), 't18-token');
    file_put_contents($file, "tsr_from-the-file\n");

    $settings = AgentSettings::fromConfig(['central_url' => CENTRAL, 'token_file' => $file, 'roots' => '']);
    expect($settings->token)->toBe('tsr_from-the-file');

    // Not both, and neither an empty file nor a missing one.
    expect(fn () => AgentSettings::fromConfig(['central_url' => CENTRAL, 'token_file' => $file, 'token' => 'tsr_x']))->toThrow(SatelliteMisconfigured::class);
    file_put_contents($file, "  \n");
    expect(fn () => AgentSettings::fromConfig(['central_url' => CENTRAL, 'token_file' => $file]))->toThrow(SatelliteMisconfigured::class);
    unlink($file);
    expect(fn () => AgentSettings::fromConfig(['central_url' => CENTRAL, 'token_file' => $file]))->toThrow(SatelliteMisconfigured::class);
});

it('refuses settings that would send the token somewhere unsafe, without repeating a value', function (array $config, string $names) {
    try {
        AgentSettings::fromConfig($config);
        $this->fail('the settings should have been refused');
    } catch (SatelliteMisconfigured $refused) {
        expect($refused->getMessage())->toContain($names)
            ->and($refused->getMessage())->not->toContain('tsr_secret-value')
            ->and($refused->getMessage())->not->toContain('user:pass');
    }
})->with([
    'plain http to another host' => [['central_url' => 'http://central.example.org', 'token' => 'tsr_secret-value'], 'TESSERARR_CENTRAL_URL'],
    'credentials in the address' => [['central_url' => 'https://user:pass@central.example.org', 'token' => 'tsr_secret-value'], 'TESSERARR_CENTRAL_URL'],
    'a query in the address' => [['central_url' => 'https://central.example.org/?token=tsr_secret-value', 'token' => 'tsr_secret-value'], 'TESSERARR_CENTRAL_URL'],
    'no address' => [['token' => 'tsr_secret-value'], 'TESSERARR_CENTRAL_URL'],
    'no token' => [['central_url' => 'https://central.example.org'], 'TESSERARR_SATELLITE_TOKEN'],
    'a token with a space' => [['central_url' => 'https://central.example.org', 'token' => "tsr_secret-value\nX-Evil: 1"], 'token'],
    'a relative root' => [['central_url' => 'https://central.example.org', 'token' => 'tsr_secret-value', 'roots' => 'tv=relative/path'], 'TESSERARR_SATELLITE_ROOTS'],
    'a doubled root name' => [['central_url' => 'https://central.example.org', 'token' => 'tsr_secret-value', 'roots' => 'tv=/a,TV=/b'], 'TESSERARR_SATELLITE_ROOTS'],
]);

it('accepts plain http for a literal loopback address only', function (string $url) {
    expect(AgentSettings::fromConfig(['central_url' => $url, 'token' => 'tsr_x'])->centralUrl)->toBe(rtrim($url, '/'));
})->with([
    'ipv4 loopback' => ['http://127.0.0.1:8000/'],
    'ipv4 loopback net' => ['http://127.5.6.7'],
    'ipv6 loopback' => ['http://[::1]:8000'],
]);

it('refuses plain http for the name localhost and for any other address', function (string $url) {
    AgentSettings::fromConfig(['central_url' => $url, 'token' => 'tsr_x']);
})->with([
    'the name localhost' => ['http://localhost'],
    'a non-loopback address' => ['http://192.0.2.5'],
    'a host name' => ['http://central.example'],
])->throws(SatelliteMisconfigured::class);

// --- the roots and the jobs ------------------------------------------------

it('parses the local roots', function () {
    $roots = LocalRoots::parse(' tv=/srv/tv/ , Film Archive=/srv/film ,, ');

    expect($roots->names())->toBe(['tv', 'Film Archive'])
        ->and($roots->path('tv'))->toBe('/srv/tv')
        ->and($roots->has('film archive'))->toBeFalse()
        ->and(LocalRoots::parse(null)->names())->toBe([]);
});

/** A satellite root with a few entries, and a secret outside it. */
function runnerWithRoot(): array
{
    $base = realpath(sys_get_temp_dir()).'/t18-roots-'.bin2hex(random_bytes(4));
    mkdir("{$base}/tv/season1", 0o755, true);
    mkdir("{$base}/outside", 0o755, true);
    file_put_contents("{$base}/tv/readme.txt", 'x');
    file_put_contents("{$base}/outside/secret.txt", 'x');
    symlink("{$base}/outside", "{$base}/tv/escape");

    return [new JobRunner(LocalRoots::of(['tv' => "{$base}/tv"]), '0.1.0'), $base];
}

it('answers a probe with its version and its root names, no paths', function () {
    [$runner, $base] = runnerWithRoot();
    $outcome = $runner->run('probe', []);

    expect($outcome->status)->toBe('done')
        ->and($outcome->result)->toBe(['ok' => true, 'version' => '0.1.0', 'protocol' => 1, 'roots' => ['tv']])
        ->and(json_encode($outcome->result))->not->toContain($base);
});

it('reads the first 1000 names in sorted order, whatever order the folder is read in', function () {
    $base = realpath(sys_get_temp_dir()).'/t18-sorted-'.bin2hex(random_bytes(4));
    mkdir($base);
    // Created in reverse, so a directory that lists in creation order starts with the largest names.
    foreach (range(2500, 1, -1) as $i) {
        touch(sprintf('%s/f%04d', $base, $i));
    }
    $outcome = (new JobRunner(LocalRoots::of(['big' => $base]), '0.1.0'))->run('index_scan', ['root' => 'big', 'path' => '', 'mode' => 'full']);
    array_map('unlink', glob($base.'/*') ?: []);
    rmdir($base);

    $names = array_column($outcome->result['entries'], 'name');
    expect($names)->toHaveCount(1000)
        ->and($names[0])->toBe('f0001')
        ->and($names[999])->toBe('f1000')
        ->and($outcome->result['truncated'])->toBeTrue();
});

it('tells a missing local root from a path escape', function () {
    $outcome = (new JobRunner(LocalRoots::of(['gone' => '/nonexistent/t18-root']), '0.1.0'))
        ->run('index_scan', ['root' => 'gone', 'path' => '', 'mode' => 'full']);

    expect($outcome->status)->toBe('failed')->and($outcome->result)->toBe(['error' => 'root_unavailable']);
});

it('rejects a job for a root the satellite does not have locally', function () {
    [$runner] = runnerWithRoot();
    $outcome = $runner->run('index_scan', ['root' => 'movies', 'path' => '', 'mode' => 'full']);

    expect($outcome->status)->toBe('failed')->and($outcome->result)->toBe(['error' => 'unknown_root']);
});

it('rejects an index_scan path escaping its local root', function (string $path) {
    [$runner] = runnerWithRoot();
    $outcome = $runner->run('index_scan', ['root' => 'tv', 'path' => $path, 'mode' => 'incremental']);

    expect($outcome->status)->toBe('failed')->and($outcome->result)->toBe(['error' => 'path_outside_share']);
})->with([
    'parent' => ['../outside'],
    'absolute' => ['/etc'],
    'a link out of the root' => ['escape'],
    'inside a link out of the root' => ['escape/secret.txt'],
    'missing' => ['season9'],
    'a NUL byte' => ["season1\0"],
]);

it('lists a folder inside its root and reports links as links', function () {
    [$runner] = runnerWithRoot();
    $outcome = $runner->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'incremental']);

    expect($outcome->status)->toBe('done')
        ->and($outcome->result['entries'])->toBe([
            ['name' => 'escape', 'type' => 'link'],
            ['name' => 'readme.txt', 'type' => 'file'],
            ['name' => 'season1', 'type' => 'dir'],
        ])
        ->and($outcome->result['truncated'])->toBeFalse();

    $file = $runner->run('index_scan', ['root' => 'tv', 'path' => 'readme.txt', 'mode' => 'full']);
    expect($file->result)->toBe(['error' => 'not_a_directory']);
});

it('fails a job of a type or a payload it cannot use', function () {
    [$runner] = runnerWithRoot();

    expect($runner->run('delete_everything', [])->result)->toBe(['error' => 'unsupported'])
        ->and($runner->run('syncthing_check', ['base_url' => 'http://127.0.0.1:8384'])->result)->toBe(['error' => 'not_implemented'])
        ->and($runner->run('index_scan', ['root' => 'tv', 'path' => ['x'], 'mode' => 'full'])->result)->toBe(['error' => 'invalid_payload'])
        ->and($runner->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'everything'])->result)->toBe(['error' => 'invalid_payload']);
});

it('reads at most 1000 names of a big folder and says the listing is cut', function () {
    $base = realpath(sys_get_temp_dir()).'/t18-big-'.bin2hex(random_bytes(4));
    mkdir($base);
    foreach (range(1, 1200) as $i) {
        touch(sprintf('%s/f%04d', $base, $i));
    }
    $outcome = (new JobRunner(LocalRoots::of(['big' => $base]), '0.1.0'))->run('index_scan', ['root' => 'big', 'path' => '', 'mode' => 'full']);
    array_map('unlink', glob($base.'/*') ?: []);
    rmdir($base);

    expect($outcome->status)->toBe('done')
        ->and($outcome->result['entries'])->toHaveCount(1000)
        ->and($outcome->result['truncated'])->toBeTrue();
});

it('names a root that is a number as a string', function () {
    $roots = LocalRoots::parse('123=/srv/a,tv=/srv/b');

    expect($roots->names())->toBe(['123', 'tv'])
        ->and($roots->has('123'))->toBeTrue()
        ->and($roots->path('123'))->toBe('/srv/a');
});
