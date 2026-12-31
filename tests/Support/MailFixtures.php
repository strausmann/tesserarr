<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support;

use App\Mail\MailAccount;
use Illuminate\Support\Facades\Http;
use Strausmann\JmapClient\Auth\AuthorizationServer;
use Strausmann\JmapClient\Discovery\DnsResolver;
use Strausmann\JmapClient\Tests\FakeDns;
use Strausmann\JmapClient\Tests\Support as Jmap;
use Symfony\Component\Process\Process;

/*
| Mail fixtures (task 10a): the recorded JMAP and OAuth answers of the package
| (packages/laravel-jmap-client/tests/Fixtures/jmap), a DNS that answers
| public addresses, and sending accounts in the states the tests need.
*/

const MAIL_HOST = 'https://mail.example.org';

/** The mark of the look-up of pendingDiscovery(), which the page sends back. */
const MAIL_DISCOVERY = 'the-look-up-the-page-showed';

/** DNS answers for the mail host; nothing in a private network. */
function fakeMailDns(array $extra = []): FakeDns
{
    $dns = new FakeDns(['mail.example.org' => ['93.184.216.20'], 'example.org' => ['93.184.216.10'], ...$extra]);
    app()->instance(DnsResolver::class, $dns);

    return $dns;
}

/** The JMAP server of the package fixtures at MAIL_HOST, plus $extra routes. */
function fakeJmapServer(array $api = ['mailboxes.json', 'identities.json', 'import-and-submit.json'], array $extra = []): void
{
    fakeMailDns();
    $session = Jmap::json('session.json');
    $session['apiUrl'] = MAIL_HOST.'/jmap/';
    $session['uploadUrl'] = MAIL_HOST.'/jmap/upload/{accountId}/';
    Http::preventStrayRequests();
    Http::fake([
        ...$extra,
        MAIL_HOST.'/jmap/session' => Http::response($session),
        MAIL_HOST.'/jmap/upload/*' => Http::response(Jmap::fixture('upload.json'), 201),
        MAIL_HOST.'/jmap/' => Http::sequence(array_map(fn (string $f) => Http::response(Jmap::fixture($f)), $api)),
    ]);
}

function authorizationServerFixture(): AuthorizationServer
{
    return AuthorizationServer::fromArray(Jmap::json('authorization-server.json'));
}

/** @param array<string, mixed> $fields */
function mailAccount(array $fields): MailAccount
{
    $account = MailAccount::current();
    $account->forceFill([
        'state' => MailAccount::READY,
        'from_address' => 'tesserarr@example.org',
        'from_name' => 'Tesserarr',
        ...$fields,
    ])->save();

    return $account->refresh();
}

function readyJmapAccount(string $auth = 'token', array $fields = []): MailAccount
{
    return mailAccount([
        'transport' => MailAccount::JMAP,
        'jmap_session_url' => MAIL_HOST.'/jmap/session',
        'jmap_auth' => $auth,
        'jmap_username' => $auth === 'password' ? 'tesserarr' : null,
        'jmap_secret' => $auth === 'oauth' ? null : 'EXAMPLE_jmap_secret_value',
        ...$fields,
    ]);
}

function readySmtpAccount(int $port, string $encryption = 'auto'): MailAccount
{
    return mailAccount([
        'transport' => MailAccount::SMTP,
        'smtp_host' => '127.0.0.1',
        'smtp_port' => $port,
        'smtp_encryption' => $encryption,
        'smtp_username' => null,
        'smtp_password' => null,
    ]);
}

/** A discovery that found the session and an authorization server. */
function pendingDiscovery(array $extra = []): MailAccount
{
    $account = MailAccount::current();
    $account->forceFill(['oauth_pending' => json_encode([
        'step' => 'discovered',
        'discovery' => MAIL_DISCOVERY,
        'address' => 'tesserarr@example.org',
        'name' => 'Media NAS',
        'session_url' => MAIL_HOST.'/jmap/session',
        'source' => 'manual',
        'metadata' => authorizationServerFixture()->toArray(),
        'methods' => ['device', 'code', 'token', 'password'],
        ...$extra,
    ], JSON_THROW_ON_ERROR)])->save();

    return $account;
}

/** A free TCP port on which nothing listens. */
function closedPort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, (int) strrpos($name, ':') + 1);
}

/** @return array{Process, int} the server of tests/Support/Mail/smtp-server.php and its port */
function smtpServer(string $mode, ?string $file = null): array
{
    $port = closedPort();
    $server = new Process([PHP_BINARY, base_path('tests/Support/Mail/smtp-server.php'), (string) $port, $mode, (string) $file]);
    $server->start();
    $server->waitUntil(fn (string $type, string $output) => str_contains($output, 'ready'));

    return [$server, $port];
}
