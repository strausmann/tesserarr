<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| A minimal SMTP server for the tests (RFC 5321, no STARTTLS, no AUTH):
| php smtp-sink.php <port file> <mode> <out file>
| mode `ok` accepts one message and writes its DATA to <out file>;
| `reject` refuses the recipient with 550 and names it, as real servers do;
| `hang` accepts the connection and never answers; `defer` refuses the recipient with 451 (try again later).
| `greet421` and `greet554` refuse the session with that code in the greeting. `auth535` and `auth454` offer AUTH
| and answer every attempt with that code.
| It binds to a free port on 127.0.0.1 and writes the port to <port file>. Both files appear with their content
| complete: the test takes their existence as the sign to read them.
*/

[$self, $portFile, $mode, $outFile] = $argv;
$publish = function (string $path, string $content): void {
    file_put_contents($path.'.part', $content);
    rename($path.'.part', $path);
};
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
$publish($portFile, substr($name, (int) strrpos($name, ':') + 1));

$client = @stream_socket_accept($server, 30);
if ($client === false) {
    exit(0);
}
if ($mode === 'hang') {
    sleep(30);
    exit(0);
}

$say = fn (string $line) => fwrite($client, $line."\r\n");
$say(match ($mode) {
    'greet421' => '421 4.3.2 sink.example.org not available',
    'greet554' => '554 5.3.2 sink.example.org no SMTP service here',
    default => '220 sink.example.org ESMTP test',
});
$data = null;
$recipient = '';
while (($line = fgets($client)) !== false) {
    $command = strtoupper(substr(trim($line), 0, 4));
    if ($data !== null) {
        if (rtrim($line, "\r\n") === '.') {
            $publish($outFile, $data);
            $data = null;
            $say('250 2.0.0 queued as EXAMPLE1');

            continue;
        }
        $data .= $line;

        continue;
    }
    match ($command) {
        'EHLO' => $say("250-sink.example.org\r\n250-8BITMIME\r\n".(str_starts_with($mode, 'auth') ? "250-AUTH PLAIN LOGIN\r\n" : '').'250 SIZE 10240000'),
        'AUTH' => $say($mode === 'auth454' ? '454 4.7.0 Temporary authentication failure' : '535 5.7.8 Authentication credentials invalid'),
        'HELO' => $say('250 sink.example.org'),
        'MAIL' => $say('250 2.1.0 OK'),
        'RCPT' => $mode === 'defer' ? $say('451 4.7.1 Please try again later') : ($mode === 'reject'
            ? $say('550 5.1.1 <'.trim(substr(trim($line), 8), '<>').'>: Recipient address rejected')
            : $say('250 2.1.5 OK')),
        'DATA' => (function () use ($say, &$data) {
            $data = '';
            $say('354 End data with <CR><LF>.<CR><LF>');
        })(),
        'RSET', 'NOOP' => $say('250 OK'),
        'QUIT' => (function () use ($say, $client) {
            $say('221 Bye');
            fclose($client);
            exit(0);
        })(),
        default => $say('502 5.5.2 Unknown command'),
    };
}
