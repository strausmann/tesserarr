<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient;

use Illuminate\Http\Client\Factory;
use Illuminate\Mail\MailManager;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Strausmann\JmapClient\Credentials\AppPassword;
use Strausmann\JmapClient\Credentials\BearerToken;
use Strausmann\JmapClient\Credentials\Credentials;
use Strausmann\JmapClient\Discovery\HostGuard;
use Strausmann\JmapClient\Discovery\SystemDnsResolver;

/**
 * Registers the mail transport `jmap` (auto-discovered). A mailer with
 * `'transport' => 'jmap'` reads from its configuration:
 *
 *   session_url          the JMAP session resource (https)
 *   token                a bearer token, or
 *   username, password   HTTP Basic with an app password
 *   allow_private_hosts  allow hosts in private networks (default false)
 *   timeout              seconds per request (default 15)
 */
final class JmapClientServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->callAfterResolving('mail.manager', function (MailManager $manager): void {
            $manager->extend('jmap', fn (array $config) => new JmapTransport(
                fn () => self::clientFor($config, $this->app->make(Factory::class), $this->app->bound(SendLedger::class) ? $this->app->make(SendLedger::class) : null),
            ));
        });
    }

    /** @param array<string, mixed> $config */
    public static function clientFor(array $config, Factory $http, ?SendLedger $ledger = null): JmapClient
    {
        $url = $config['session_url'] ?? null;
        if (! is_string($url) || $url === '') {
            throw new InvalidArgumentException('The jmap mailer needs a session_url.');
        }

        return new JmapClient(
            $http,
            $url,
            self::credentials($config),
            new HostGuard(new SystemDnsResolver, (bool) ($config['allow_private_hosts'] ?? false)),
            is_numeric($config['timeout'] ?? null) ? (int) $config['timeout'] : JmapClient::TIMEOUT,
            JmapClient::SEND_BUDGET,
            $ledger,
        );
    }

    /** @param array<string, mixed> $config */
    private static function credentials(array $config): Credentials
    {
        $token = $config['token'] ?? null;
        if (is_string($token) && $token !== '') {
            return new BearerToken($token);
        }

        $username = $config['username'] ?? null;
        $password = $config['password'] ?? null;
        if (is_string($username) && $username !== '' && is_string($password) && $password !== '') {
            return new AppPassword($username, $password);
        }

        throw new InvalidArgumentException('The jmap mailer needs a token, or a username and a password.');
    }
}
