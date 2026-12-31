<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Symfony\Component\Process\Process;

use function Tests\Support\closedPort;

/*
| A server that answers byte by byte keeps PHP inside one read, past every
| timeout per read and past a signal handler written in PHP. The time limit of
| the queue job must still end the delivery.
*/

it('ends a delivery to a server that answers byte by byte when the alarm of the job rings', function () {
    $port = closedPort();
    $server = new Process([PHP_BINARY, '-r', <<<PHP
        \$server = stream_socket_server('tcp://127.0.0.1:{$port}');
        echo "ready\n";
        \$c = stream_socket_accept(\$server, 30);
        fwrite(\$c, "220 relay.example.invalid\r\n");
        fgets(\$c);
        for (\$i = 0; \$i < 40 && @fwrite(\$c, '2') !== false; \$i++) {
            sleep(1);
        }
        PHP]);
    $server->start();
    $server->waitUntil(fn (string $type, string $output) => str_contains($output, 'ready'));

    // As the queue worker does it: a handler in PHP and an alarm.
    $sender = new Process([PHP_BINARY, '-r', <<<PHP
        require 'vendor/autoload.php';
        \$app = require 'bootstrap/app.php';
        \$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, fn () => print('handled'));
        pcntl_alarm(3);
        \$account = (new App\Mail\MailAccount)->forceFill(['smtp_host' => '127.0.0.1', 'smtp_port' => {$port}, 'smtp_encryption' => 'auto']);
        \$mail = (new Symfony\Component\Mime\Email)->from('a@example.invalid')->to('b@example.invalid')->text('x');
        \$app->make(App\Mail\Transport\AccountTransport::class)->overSmtp(\$account, \$mail);
        PHP], base_path(), null, null, 25);
    // The process ends by the signal itself, which Process reports as an exception.
    rescue(fn () => $sender->run(), report: false);
    $server->stop(0);

    expect($sender->hasBeenSignaled())->toBeTrue($sender->getOutput().$sender->getErrorOutput())
        ->and($sender->getTermSignal())->toBe(SIGALRM);
});
