<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\MailAccount;
use App\Mail\Transport\AccountTransport;
use App\Mail\Transport\DeadlineStream;
use App\Mail\Transport\SmtpTooSlow;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;

use function Tests\Support\smtpServer;

/*
| One SMTP delivery has one time budget (DeadlineStream), whatever the server
| does: a timeout per read never fires against a server that answers byte by
| byte, and nothing else ends a PHP thread inside one read.
*/

function smtpAccountOn(int $port, string $encryption): MailAccount
{
    return (new MailAccount)->forceFill(['smtp_host' => '127.0.0.1', 'smtp_port' => $port, 'smtp_encryption' => $encryption]);
}

/** Sends over the transport of $account, trusting the certificate of the test server. */
function sendTrusting(MailAccount $account, Email $mail, float $budget): void
{
    $smtp = app(AccountTransport::class)->smtp($account, $budget);
    $stream = $smtp->getStream();
    assert($stream instanceof DeadlineStream);
    $stream->setStreamOptions(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $smtp->send($mail);
}

function testMail(string $text = 'x'): Email
{
    return (new Email)->from('a@example.invalid')->to('b@example.invalid')->subject('s')->text($text);
}

it('gives a delivery up at its budget when the server answers byte by byte', function (string $mode, string $encryption) {
    [$server, $port] = smtpServer($mode);
    $started = microtime(true);
    try {
        app(AccountTransport::class)->overSmtp(smtpAccountOn($port, $encryption), testMail(), budget: 2);
        $thrown = null;
    } catch (Throwable $e) {
        $thrown = $e;
    } finally {
        $server->stop(0);
    }

    expect($thrown)->toBeInstanceOf(SmtpTooSlow::class)
        ->and((string) $thrown->getMessage())->not->toContain('@')
        ->and(microtime(true) - $started)->toBeGreaterThan(1.5)->toBeLessThan(6.0);
})->with([
    'plain' => ['drip-ehlo', 'auto'],
    'the handshake of STARTTLS' => ['drip-handshake', 'starttls'],
]);

// Behind TLS: the certificate of the test server is not trusted by default, so the stream is asked directly.
it('gives a delivery up at its budget when the server answers byte by byte inside TLS', function () {
    [$server, $port] = smtpServer('drip-after-tls');
    $smtp = app(AccountTransport::class)->smtp(smtpAccountOn($port, 'starttls'), 2);
    $stream = $smtp->getStream();
    assert($stream instanceof DeadlineStream);
    $stream->setStreamOptions(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $started = microtime(true);

    expect(fn () => $smtp->send(testMail()))->toThrow(TransportException::class)
        ->and($stream->expired())->toBeTrue()
        ->and(microtime(true) - $started)->toBeGreaterThan(1.5)->toBeLessThan(6.0);
    $server->stop(0);
});

it('gives a delivery up at its budget when the server stops reading a large mail', function () {
    [$server, $port] = smtpServer('stall-data');
    $started = microtime(true);

    expect(fn () => app(AccountTransport::class)->overSmtp(smtpAccountOn($port, 'auto'), testMail(str_repeat('large mail ', 2_000_000)), budget: 3))
        ->toThrow(SmtpTooSlow::class)
        ->and(microtime(true) - $started)->toBeLessThan(9.0);
    $server->stop(0);
});

it('delivers a small and a large mail unchanged, in plain text and with STARTTLS', function (string $mode, string $encryption, int $lines) {
    $file = tempnam(sys_get_temp_dir(), 'tesserarr-mail');
    [$server, $port] = smtpServer($mode, $file);
    $text = implode("\n", array_map(fn (int $n) => '.line '.$n.' of the mail', range(1, $lines)));

    sendTrusting(smtpAccountOn($port, $encryption), testMail($text), 30);
    $server->wait();
    $received = (string) file_get_contents($file);
    unlink($file);

    // A leading dot travels doubled; the body is quoted-printable.
    $body = explode("\r\n\r\n", $received, 2)[1];
    $body = quoted_printable_decode((string) preg_replace('/^\./m', '', $body));
    expect(hash('sha256', rtrim(str_replace("\r\n", "\n", $body))))->toBe(hash('sha256', $text));
})->with([
    'small, plain' => ['ok', 'auto', 3],
    'large, plain' => ['ok', 'auto', 150_000],
    'small, STARTTLS' => ['starttls', 'starttls', 3],
    'large, STARTTLS' => ['starttls', 'starttls', 150_000],
]);

it('gives the queue 45 seconds and a request that waits 15', function () {
    $budget = function (MailAccount $account): float {
        $stream = app(AccountTransport::class)->smtp($account)->getStream();

        return (new ReflectionProperty($stream, 'budget'))->getValue($stream);
    };

    expect($budget(smtpAccountOn(25, 'auto')))->toBe(45.0);

    Route::get('/smtp-budget-probe', fn () => (string) $budget(smtpAccountOn(25, 'auto')));
    $this->get('/smtp-budget-probe')->assertSeeText('15');
});
