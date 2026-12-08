<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| The Plex sign-in over the REAL transport (task 14): GuardedOidcClient with
| Guzzle and libcurl, a real TLS handshake, against a local https server
| that stands in for plex.tv (tests/Support/Plex/tls_server.php, a child
| process on a free port of 127.0.0.1), the client in a child process of its own
| (transport_client.php) whose libcurl trusts that certificate. The feature tests answer in process
| (FakePlex) and cannot see an error of the HTTP stack: task 13 shipped a
| client that failed on every real request because of it. Only the address
| is faked: plex.tv resolves to 127.0.0.1, which the policy accepts for this
| one name, and the self-signed certificate is trusted through curl.cainfo
| (verification stays on).
*/

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/plex-transport-'.bin2hex(random_bytes(6));
    mkdir($this->dir, 0700);
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    file_put_contents($this->dir.'/openssl.cnf', "[req]\ndistinguished_name=dn\nx509_extensions=ext\nprompt=no\n[dn]\nCN=plex.tv\n[ext]\nsubjectAltName=DNS:plex.tv\nbasicConstraints=critical,CA:TRUE\n");
    $options = ['config' => $this->dir.'/openssl.cnf', 'digest_alg' => 'sha256', 'x509_extensions' => 'ext'];
    $csr = openssl_csr_new(['commonName' => 'plex.tv'], $key, $options);
    $cert = openssl_csr_sign($csr, null, $key, 1, $options);
    openssl_x509_export($cert, $certPem);
    openssl_pkey_export($key, $keyPem);
    file_put_contents($this->dir.'/server.pem', $certPem.$keyPem);
    file_put_contents($this->dir.'/ca.pem', $certPem);
    $this->log = $this->dir.'/requests.log';

});

afterEach(function () {
    if (isset($this->server) && is_resource($this->server)) {
        proc_terminate($this->server);
        proc_close($this->server);
    }
    array_map('unlink', glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
});

it('runs the whole pin flow through the real http client against a tls server', function () {
    $this->server = proc_open(
        [PHP_BINARY, base_path('tests/Support/Plex/tls_server.php'), $this->dir.'/server.pem', $this->log, '3'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $ready = trim((string) fgets($pipes[1]));
    expect($ready)->toStartWith('ready ');
    $port = (int) substr($ready, strlen('ready '));

    // A proxy in the environment must not carry the request (task 13, rereview N2).
    $environment = ['HTTPS_PROXY' => 'http://127.0.0.1:9', 'ALL_PROXY' => 'http://127.0.0.1:9', 'PLEX_TRANSPORT_PORT' => (string) $port, 'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key')];
    $client = proc_open(
        [PHP_BINARY, '-d', 'curl.cainfo='.$this->dir.'/ca.pem', '-d', 'openssl.cafile='.$this->dir.'/ca.pem', base_path('tests/Support/Plex/transport_client.php')],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $clientPipes,
        base_path(),
        $environment + getenv(),
    );
    $answer = json_decode((string) stream_get_contents($clientPipes[1]), true);
    $errors = stream_get_contents($clientPipes[2]);
    proc_close($client);

    expect($answer)->toBeArray("the client answered nothing: $errors")
        ->and($answer['pin'] ?? null)->toMatchArray(['id' => 5150, 'code' => 'transportcode'])
        ->and($answer['pin']['authUrl'])->toStartWith('https://app.plex.tv/auth#?clientID=')
        ->and($answer['claim'] ?? null)->toBe(['subject' => '31337', 'username' => 'transport']);
    $seen = array_map(fn (string $line) => json_decode($line, true), file($this->log, FILE_IGNORE_NEW_LINES) ?: []);
    expect(array_column($seen, 'request'))->toBe([
        'POST /api/v2/pins HTTP/1.1',
        'GET /api/v2/pins/5150?code=transportcode HTTP/1.1',
        'GET /api/v2/user HTTP/1.1',
    ]);
    // The token went to the account question only, as a header.
    expect($seen[0]['head'])->not->toContain('X-Plex-Token')
        ->and($seen[1]['head'])->not->toContain('X-Plex-Token')
        ->and($seen[2]['head'])->toContain('X-Plex-Token: synthetic-transport-token')
        ->and($seen[2]['head'])->toContain('X-Plex-Product: Tesserarr');
});
