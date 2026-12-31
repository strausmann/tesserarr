<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Tests\Support\EnvSnapshot;

beforeEach(function () {
    $this->env = (new EnvSnapshot)->set(['TESSERARR_TRUSTED_PROXIES' => '192.0.2.1']);
    $this->refreshApplication();

    $this->logFile = tempnam(sys_get_temp_dir(), 'access-log-');
    config(['logging.channels.access.handler_with.stream' => $this->logFile]);

    Route::get('/_probe/access-log', fn () => response('hello', 201));
});

afterEach(function () {
    $this->env->restore();
    @unlink($this->logFile);
});

function accessLogLines(string $file): array
{
    return array_values(array_filter(explode("\n", (string) file_get_contents($file))));
}

it('logs the real client address in combined format', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
        ->withHeaders([
            'X-Forwarded-For' => '198.51.100.7',
            'Referer' => 'https://example.invalid/start',
            'User-Agent' => 'probe/1.0',
        ])
        ->get('/_probe/access-log');

    $lines = accessLogLines($this->logFile);

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toMatch(
            '~^198\.51\.100\.7 - - \[\d{2}/[A-Z][a-z]{2}/\d{4}:\d{2}:\d{2}:\d{2} [+-]\d{4}\] "GET /_probe/access-log HTTP/1\.1" 201 5 "https://example\.invalid/start" "probe/1\.0"$~',
        );
});

it('logs the peer address when the request does not come from a trusted proxy', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])
        ->withHeader('X-Forwarded-For', '198.51.100.7')
        ->get('/_probe/access-log');

    expect(accessLogLines($this->logFile)[0])->toStartWith('192.0.2.2 - - [');
});

it('redacts query string values', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])
        ->get('/_probe/access-log?token=s3cr3t&page=2');

    expect(accessLogLines($this->logFile)[0])
        ->toContain('"GET /_probe/access-log?token=[redacted]&page=[redacted] HTTP/1.1"')
        ->not->toContain('s3cr3t');
});

it('escapes quotes and control characters so a header cannot forge a log line', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])
        ->withHeader('User-Agent', "evil\" 200 0 \"-\" \"x\nforged line")
        ->get('/_probe/access-log');

    $lines = accessLogLines($this->logFile);

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toEndWith('"evil\\" 200 0 \\"-\\" \\"x\\x0Aforged line"');
});

it('keeps the whole line of a request that names a database error', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])
        ->withHeader('User-Agent', 'SQLSTATE[22P02] (Connection: a, SQL: b) probe/1.0')
        ->get('/_probe/access-log');

    expect(accessLogLines($this->logFile)[0])->toEndWith('"SQLSTATE[22P02] (Connection: a, SQL: b) probe/1.0"');
});

it('logs only scheme, host and path of the referer', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])
        ->withHeader('Referer', 'https://example.invalid:8443/invite/accept?token=s3cr3t#frag')
        ->get('/_probe/access-log');

    expect(accessLogLines($this->logFile)[0])
        ->toContain(' "https://example.invalid:8443/invite/accept" ')
        ->not->toContain('s3cr3t')
        ->not->toContain('frag');
});

it('redacts the token of a confirmation link in the request target and the referer', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])
        ->withHeader('Referer', 'https://example.invalid/email/confirm/r3f3r3rT0k3n')
        ->get('/email/confirm/s3cr3tT0k3n');

    expect(accessLogLines($this->logFile)[0])
        ->toContain('"GET /email/confirm/[redacted] HTTP/1.1"')
        ->toContain(' "https://example.invalid/email/confirm/[redacted]" ')
        ->not->toContain('s3cr3tT0k3n')
        ->not->toContain('r3f3r3rT0k3n');
});
