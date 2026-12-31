<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// A small SMTP server for one connection, for SmtpDeadlineTest: `php smtp-server.php <port> <mode> [<file>]`.
// Modes: ok (takes the mail and writes it to <file>), starttls (the same after STARTTLS, self-signed),
// drip-ehlo, drip-handshake, drip-after-tls (byte by byte, never a whole answer), stall-data (stops reading),
// mute-noop (takes a mail, then never answers NOOP), endless-line and endless-lines (more answer to EHLO than a
// client should read, then silence), long-ehlo (a long but ordinary EHLO answer), wordy (long answers, many mails).

[, $port, $mode] = $argv;
$file = $argv[3] ?? null;

$tls = in_array($mode, ['starttls', 'drip-handshake', 'drip-after-tls'], true);
$options = [];
if ($tls) {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 1);
    openssl_x509_export($certificate, $pem);
    openssl_pkey_export($key, $private);
    $local = tempnam(sys_get_temp_dir(), 'tesserarr-smtp');
    file_put_contents($local, $pem.$private);
    register_shutdown_function(fn () => @unlink($local));
    $options['ssl'] = ['local_cert' => $local];
}

$server = stream_socket_server('tcp://127.0.0.1:'.$port, $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create($options));
echo "ready\n";
$c = stream_socket_accept($server, 30);
stream_set_timeout($c, 30);
$say = fn (string $line) => @fwrite($c, $line."\r\n");
$drip = function (string $byte) use ($c): void {
    for ($i = 0; $i < 200 && @fwrite($c, $byte) !== false; $i++) {
        usleep(200_000);
    }
    exit;
};

$say('220 relay.example.invalid');
while (($line = fgets($c)) !== false) {
    $verb = strtoupper(substr($line, 0, 4));
    if ($verb === 'EHLO' || $verb === 'HELO') {
        if ($mode === 'drip-ehlo') {
            $drip('2');
        }
        if ($mode === 'drip-after-tls' && ($encrypted ?? false)) {
            $drip('2');
        }
        if ($mode === 'endless-line' || $mode === 'endless-lines') {
            // Past the limit of the client and no end: a client that reads on waits until its budget is used up.
            @fwrite($c, $mode === 'endless-line' ? '250-'.str_repeat('a', 6_000) : str_repeat("250-more\r\n", 10_000));
            sleep(30);
            exit;
        }
        if ($mode === 'long-ehlo') {
            for ($i = 0; $i < 60; $i++) {
                $say('250-X-EXTENSION'.$i.' '.str_repeat('a', 480));
            }
        }
        if ($tls && ! ($encrypted ?? false)) {
            $say('250-relay.example.invalid');
            $say('250 STARTTLS');
        } else {
            $say('250 relay.example.invalid');
        }
    } elseif ($verb === 'STAR') {
        $say('220 go on');
        if ($mode === 'drip-handshake') {
            // The header of a long TLS record, and then its body without an end.
            fwrite($c, "\x16\x03\x03\x40\x00");
            $drip("\x00");
        }
        $encrypted = stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
    } elseif ($verb === 'DATA') {
        $say('354 go on');
        if ($mode === 'stall-data') {
            sleep(30);
            exit;
        }
        $mail = '';
        while (($data = fgets($c)) !== false && $data !== ".\r\n") {
            $mail .= $data;
        }
        file_put_contents($file, $mail);
        $say('250 queued');
    } elseif ($verb === 'NOOP' && $mode === 'mute-noop') {
        sleep(30);
        exit;
    } elseif ($verb === 'QUIT') {
        $say('221 bye');
        break;
    } else {
        $say($mode === 'wordy' ? '250 '.str_repeat('a', 4_000) : '250 ok');
    }
}
