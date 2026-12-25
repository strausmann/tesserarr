<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\Probes\ConnectFailed;
use App\Connections\Probes\GuardedGet;
use App\Connections\Probes\ResponseTooLarge;
use App\Connections\TransportFailure;
use Illuminate\Http\Client\ConnectionException;

/*
| The hard limits of the one place that sends a key (GuardedGet): bytes while the answer arrives, also without a
| Content-Length, and the total time. A real server answers (php -S, tests/Support/Http/limits-router.php): a fake
| client never calls the progress callback.
*/

const LIMITS_PORT = 18_765;

beforeAll(function () {
    $GLOBALS['limitsServer'] = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:'.LIMITS_PORT, __DIR__.'/../../Support/Http/limits-router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
        $pipes,
        null,
        ['PHP_CLI_SERVER_WORKERS' => '4'],
    );
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', LIMITS_PORT, $errno, $error, 0.1);
        if ($socket !== false) {
            fclose($socket);

            return;
        }
        usleep(100_000);
    }
});

afterAll(function () {
    if (is_resource($GLOBALS['limitsServer'] ?? null)) {
        proc_terminate($GLOBALS['limitsServer']);
        proc_close($GLOBALS['limitsServer']);
    }
});

function limitsUrl(string $path): string
{
    return 'http://127.0.0.1:'.LIMITS_PORT.$path;
}

it('answers a normal request', function () {
    expect(GuardedGet::send(limitsUrl('/ok'), [])->json('ok'))->toBeTrue();
});

it('stops an answer that never ends and does not say how large it is, at 1 MiB', function () {
    $started = microtime(true);

    expect(fn () => GuardedGet::send(limitsUrl('/endless'), []))->toThrow(ResponseTooLarge::class)
        // The size is what stops it, not the 10 s.
        ->and(microtime(true) - $started)->toBeLessThan(5.0);
});

it('stops an answer that says it is too large at once, as a bad answer and not as a failed connection', function () {
    $thrown = null;
    try {
        GuardedGet::send(limitsUrl('/declared'), []);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(ResponseTooLarge::class)->and($thrown)->not->toBeInstanceOf(ConnectionException::class);
});

it('asks for identity and refuses an encoded answer that would swell past the limit once unpacked', function () {
    expect(GuardedGet::send(limitsUrl('/echo-encoding'), [])->json('accept_encoding'))->toBe('identity');

    $started = memory_get_peak_usage();
    $thrown = null;
    try {
        GuardedGet::send(limitsUrl('/gzip'), []);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(ResponseTooLarge::class)->and($thrown)->not->toBeInstanceOf(ConnectionException::class)
        ->and(memory_get_peak_usage() - $started)->toBeLessThan(2 * 1024 * 1024);
});

it('holds the total time of an answer that keeps coming slowly', function () {
    $started = microtime(true);
    $thrown = null;
    try {
        GuardedGet::send(limitsUrl('/drip'), [], 1.0);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(ConnectionException::class)
        ->and(TransportFailure::classOf($thrown))->toBe('timeout')
        ->and(microtime(true) - $started)->toBeLessThan(3.0);
});

it('says a port nobody listens on is refused, from the error code of the system', function () {
    $thrown = null;
    try {
        // Port 1 of this host: nothing listens there, the kernel answers with a reset.
        GuardedGet::send('http://127.0.0.1:1/', []);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    // libcurl 8 writes "Could not connect to server" here: the words do not tell, the code does.
    expect($thrown)->toBeInstanceOf(ConnectFailed::class)
        ->and($thrown->osError)->toBe(111)
        ->and(TransportFailure::classOf($thrown))->toBe('refused');
});

it('reads the class from the error code, whatever the words say', function (int $code, string $class) {
    $failure = new ConnectFailed('cURL error 7: Failed to connect: Could not connect to server', $code);

    expect(TransportFailure::classOf($failure))->toBe($class);
})->with([
    'refused' => [111, 'refused'],
    'network unreachable' => [101, 'network_unreachable'],
    'host unreachable' => [113, 'network_unreachable'],
    'anything else' => [0, 'connect_failed'],
]);
