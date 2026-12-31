<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\MailAccount;
use App\Mail\MailDeliveryFailed;
use App\Mail\TestMail;
use App\Mail\Transport\AccountTransport;
use App\Mail\Transport\DeadlineSmtpTransport;
use App\Mail\Transport\DeadlineStream;
use App\Mail\Transport\SmtpAnswerTooLarge;
use App\Mail\Transport\SmtpTooSlow;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Process\Process;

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

/*
| The emergency mailer MAIL_MAILER=smtp has the same budget (DeadlineSmtpTransport).
*/

/** @param array<string, mixed> $settings over mail.mailers.smtp of config/mail.php */
function emergencyMailer(int $port, array $settings = []): Mailer
{
    config(['mail.mailers.smtp' => [...config('mail.mailers.smtp'), 'host' => '127.0.0.1', 'port' => $port, ...$settings]]);
    Mail::purge('smtp');

    return Mail::mailer('smtp');
}

it('gives a mail of the emergency mailer up and names the timeout', function () {
    [$server, $port] = smtpServer('drip-ehlo');
    Route::get('/emergency-mail-probe', function () use ($port) {
        try {
            emergencyMailer($port)->to('b@example.invalid')->sendNow(new TestMail('Tesserarr', 'smtp'));

            return 'sent';
        } catch (MailDeliveryFailed $e) {
            return (string) $e->reason;
        }
    });
    $started = microtime(true);

    $this->get('/emergency-mail-probe')->assertContent('smtp_timeout');
    $server->stop(0);

    expect(microtime(true) - $started)->toBeLessThan(AccountTransport::REQUEST_BUDGET + 8);
});

it('delivers with the emergency mailer as before, in plain text and with STARTTLS', function (string $mode) {
    $file = tempnam(sys_get_temp_dir(), 'tesserarr-mail');
    [$server, $port] = smtpServer($mode, $file);

    emergencyMailer($port, ['verify_peer' => false, 'require_tls' => $mode === 'starttls'])
        ->raw('the body of the mail', fn ($message) => $message->to('b@example.invalid')->subject('s'));
    $server->wait();

    expect((string) file_get_contents($file))->toContain('the body of the mail')->toContain('b@example.invalid');
    unlink($file);
})->with(['ok', 'starttls']);

it('sends nothing in plain text when the emergency mailer requires TLS and the server offers none', function () {
    $file = tempnam(sys_get_temp_dir(), 'tesserarr-mail');
    [$server, $port] = smtpServer('ok', $file);

    expect(fn () => emergencyMailer($port, ['require_tls' => true])->raw('secret', fn ($message) => $message->to('b@example.invalid')->subject('s')))
        ->toThrow(TransportException::class, 'TLS required')
        ->and((string) file_get_contents($file))->toBe('');
    $server->stop(0);
    unlink($file);
});

it('keeps the settings of the emergency mailer', function () {
    $transport = emergencyMailer(2525, [
        'scheme' => 'smtps', 'username' => 'relay', 'password' => 'secret', 'local_domain' => 'app.example.invalid',
        'timeout' => 7, 'verify_peer' => false, 'peer_fingerprint' => 'ab12', 'source_ip' => '127.0.0.1',
    ])->getSymfonyTransport();
    assert($transport instanceof DeadlineSmtpTransport);
    $stream = $transport->stream();
    $read = fn (string $property) => (new ReflectionProperty($stream, $property))->getValue($stream);

    expect((string) $transport)->toBe('smtps://127.0.0.1:2525')
        ->and($transport->smtp->getUsername())->toBe('relay')
        ->and($transport->smtp->getPassword())->toBe('secret')
        ->and($transport->smtp->getLocalDomain())->toBe('app.example.invalid')
        ->and($read('idle'))->toBe(7.0)
        ->and($read('options'))->toBe([
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'peer_fingerprint' => 'ab12'],
            'socket' => ['bindto' => '127.0.0.1:0'],
        ]);

    $url = emergencyMailer(2525, ['scheme' => null, 'url' => 'smtp://someone:word@relay.example.invalid:587'])->getSymfonyTransport();
    assert($url instanceof DeadlineSmtpTransport);
    expect((string) $url)->toBe('smtp://relay.example.invalid:587')->and($url->smtp->getUsername())->toBe('someone');
});

it('gives each mail its own budget over a connection the worker keeps', function () {
    $file = tempnam(sys_get_temp_dir(), 'tesserarr-mail');
    [$server, $port] = smtpServer('ok', $file);
    $transport = DeadlineSmtpTransport::replacing(new EsmtpTransport('127.0.0.1', $port), fn (): float => 1.0);

    $transport->send(testMail('first'));
    usleep(1_500_000);
    $transport->send(testMail('second'));
    $transport->smtp->stop();
    $server->wait();

    expect((string) file_get_contents($file))->toContain('second');
    unlink($file);
});

it('gives a delivery one budget, the reconnect after a silent kept connection included', function () {
    $file = tempnam(sys_get_temp_dir(), 'tesserarr-mail');
    [$server, $port] = smtpServer('mute-noop', $file);
    $transport = DeadlineSmtpTransport::replacing(new EsmtpTransport('127.0.0.1', $port), fn (): float => 2.0);
    $transport->smtp->setPingThreshold(0);
    $transport->send(testMail('first'));
    usleep(10_000);
    $started = microtime(true);

    expect(fn () => $transport->send(testMail('second')))->toThrow(SmtpTooSlow::class)
        ->and(microtime(true) - $started)->toBeGreaterThan(1.5)->toBeLessThan(3.5);
    $server->stop(0);
    unlink($file);
});

/*
| The answers of one delivery are bounded as well (DeadlineStream): a server without an end would fill the memory.
*/

it('gives a delivery up when the server answers with more than a mail server sends', function (string $mode) {
    [$server, $port] = smtpServer($mode);
    $started = microtime(true);
    try {
        app(AccountTransport::class)->overSmtp(smtpAccountOn($port, 'auto'), testMail(), budget: 5);
        $thrown = null;
    } catch (Throwable $e) {
        $thrown = $e;
    } finally {
        $server->stop(0);
    }

    expect($thrown)->toBeInstanceOf(SmtpAnswerTooLarge::class)
        ->and($thrown->getMessage())->not->toContain('aaa')->not->toContain('250')->not->toContain('127.0.0.1')
        ->and(microtime(true) - $started)->toBeLessThan(4.0);
})->with(['endless-line', 'endless-lines']);

it('does not buffer a line that never ends', function () {
    // In a process of its own with little memory: without a length fgets gathers the line until the memory is gone.
    $reader = new Process([PHP_BINARY, base_path('tests/Support/Mail/read-endless-line.php')]);
    $reader->run();

    expect($reader->getOutput().$reader->getErrorOutput())->toBe('too-large');
});

it('takes a long EHLO answer and delivers', function () {
    $file = tempnam(sys_get_temp_dir(), 'tesserarr-mail');
    [$server, $port] = smtpServer('long-ehlo', $file);

    app(AccountTransport::class)->overSmtp(smtpAccountOn($port, 'auto'), testMail('after a long answer'), budget: 10);
    $server->wait();

    expect((string) file_get_contents($file))->toContain('after a long answer');
    unlink($file);
});

it('counts the answers per delivery, not over a connection the worker keeps', function () {
    $file = tempnam(sys_get_temp_dir(), 'tesserarr-mail');
    [$server, $port] = smtpServer('wordy', $file);
    $transport = DeadlineSmtpTransport::replacing(new EsmtpTransport('127.0.0.1', $port), fn (): float => 10.0);

    // Each mail reads about 12 KiB: twelve of them are more than the limit of one delivery.
    foreach (range(1, 12) as $n) {
        $transport->send(testMail('mail '.$n));
    }
    $transport->smtp->stop();
    $server->wait();

    expect((string) file_get_contents($file))->toContain('mail 12');
    unlink($file);
});

it('names the kind of TLS that could not be set up', function (string $encryption, string $mode, string $named) {
    [$server, $port] = smtpServer($mode);

    expect(fn () => app(AccountTransport::class)->smtp(smtpAccountOn($port, $encryption), 5)->send(testMail()))
        ->toThrow(TransportException::class, 'Unable to connect with '.$named.':');
    $server->stop(0);
})->with([
    'TLS from the start' => ['tls', 'ok', 'TLS'],
    'STARTTLS' => ['starttls', 'starttls', 'STARTTLS'],
]);
