<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Every outgoing client over the REAL transport (Guzzle and libcurl, a TLS
| handshake) against a server that answers compressed, too large, or without
| saying how long it is (tests/Support/Http). A fake client cannot show this:
| decoding, proxies and limits happen in libcurl and Guzzle.
*/

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/hostile-'.bin2hex(random_bytes(6));
    mkdir($this->dir, 0700);
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    file_put_contents($this->dir.'/openssl.cnf', "[req]\ndistinguished_name=dn\nx509_extensions=ext\nprompt=no\n[dn]\nCN=hostile.invalid\n[ext]\nsubjectAltName=DNS:hostile.invalid,IP:127.0.0.1\nbasicConstraints=critical,CA:TRUE\n");
    $options = ['config' => $this->dir.'/openssl.cnf', 'digest_alg' => 'sha256', 'x509_extensions' => 'ext'];
    $csr = openssl_csr_new(['commonName' => 'hostile.invalid'], $key, $options);
    openssl_x509_export(openssl_csr_sign($csr, null, $key, 1, $options), $certPem);
    openssl_pkey_export($key, $keyPem);
    file_put_contents($this->dir.'/server.pem', $certPem.$keyPem);
    file_put_contents($this->dir.'/ca.pem', $certPem);

    $this->server = proc_open(
        [PHP_BINARY, base_path('tests/Support/Http/hostile_tls_server.php'), $this->dir.'/server.pem'],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    $ready = trim((string) fgets($pipes[1]));
    expect($ready)->toStartWith('ready ');
    $this->port = (int) substr($ready, strlen('ready '));
});

afterEach(function () {
    if (isset($this->server) && is_resource($this->server)) {
        proc_terminate($this->server);
        proc_close($this->server);
    }
    array_map('unlink', glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
});

/** @return array<string, array<string, mixed>> what each client of hostile_client.php ended with */
function askHostile(object $test, string $kind): array
{
    // A proxy in the environment (nothing listens there) must not carry any of the requests.
    $environment = [
        'HTTPS_PROXY' => 'http://127.0.0.1:9', 'ALL_PROXY' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9',
        'HOSTILE_CA' => $test->dir.'/ca.pem', 'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'),
    ];
    $client = proc_open(
        [PHP_BINARY, '-d', 'curl.cainfo='.$test->dir.'/ca.pem', '-d', 'openssl.cafile='.$test->dir.'/ca.pem', base_path('tests/Support/Http/hostile_client.php'), (string) $test->port, $kind],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        base_path(),
        $environment + getenv(),
    );
    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    proc_close($client);
    $lines = explode("\n", trim($output));
    $answer = json_decode(end($lines), true);

    expect($answer)->toBeArray("the client answered nothing: $output $errors")
        ->and(array_keys($answer))->toBe(['oidc', 'jmap', 'discovery', 'token', 'metadata', 'satellite']);

    return $answer;
}

it('reads a small answer, so the refusals below are about the answer', function () {
    $answer = askHostile($this, 'ok');

    expect($answer['oidc']['ok'] ?? null)->toBe('200', json_encode($answer['oidc']))
        ->and($answer['token']['ok'] ?? null)->toBe('200', json_encode($answer['token']))
        ->and($answer['satellite']['ok'] ?? null)->toBe('200', json_encode($answer['satellite']))
        // The JMAP calls get JSON that is no session: they read it and say so.
        ->and($answer['jmap']['failed'] ?? '')->not->toContain('ResponseRefused')
        ->and($answer['jmap']['failed'] ?? '')->not->toContain('ConnectionFailed');
});

it('refuses a compressed, an oversized and an endless answer without holding it', function (string $kind, string $reason) {
    $answer = askHostile($this, $kind);

    expect($answer['jmap']['reason'] ?? null)->toBe($reason, json_encode($answer['jmap']))
        ->and($answer['token']['reason'] ?? null)->toBe($reason, json_encode($answer['token']))
        ->and($answer['metadata']['ok'] ?? null)->toBeNull()
        ->and($answer['metadata']['reason'] ?? null)->toBe($reason, json_encode($answer['metadata']))
        ->and($answer['discovery']['reason'] ?? null)->toBe('no_session_at_url', json_encode($answer['discovery']))
        ->and($answer['oidc']['reason'] ?? null)->not->toBeNull(json_encode($answer['oidc']))
        ->and($answer['oidc']['failed'] ?? '')->toContain('OidcTransportFailed')
        // The satellite counts it as a failed call (status 0).
        ->and($answer['satellite']['ok'] ?? null)->toBe('0', json_encode($answer['satellite']));

    // The gzip answer unpacks to 32 MiB; none of the clients may have built it.
    foreach ($answer as $name => $result) {
        expect($result['grew'])->toBeLessThan(16 * 1024 * 1024, "$name held the answer");
    }
})->with([
    'compressed' => ['gzip', 'encoded_answer'],
    'declared too large' => ['declared', 'answer_too_large'],
    'endless' => ['endless', 'answer_too_large'],
]);
