<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\ConfigurationUrlParser;
use InvalidArgumentException;

/**
 * The mail leaves over the account of the settings page (`tesserarr`), or in
 * an emergency over `jmap` or `smtp`, and no other way. The other transports
 * of the framework are not safe for this: `failover` and `roundrobin` write
 * the answer of the server, which may name the recipient, into the log, `log`
 * writes the whole mail there, and `sendmail` has no time budget. The
 * framework brings them back into config/mail.php, so they are taken out of
 * the configuration (AppServiceProvider) and refused at the start.
 */
final class RequiredMailer
{
    /**
     * The mailers there are in an environment: `log` and `array` only on a developer's machine and in tests.
     *
     * @return list<string>
     */
    public static function supported(string $environment): array
    {
        return ['tesserarr', 'jmap', 'smtp', ...(in_array($environment, ['local', 'testing'], true) ? ['log', 'array'] : [])];
    }

    /** What is wrong with the configured mailer, or null. Never names a value of the configuration. */
    public static function problem(Repository $config, string $environment): ?string
    {
        $mailer = $config->get('mail.default');
        if (! in_array($mailer, self::supported($environment), true)) {
            return 'MAIL_MAILER must be tesserarr, jmap or smtp: remove the variable or set one of these (log and array only with APP_ENV=local).';
        }
        if ($mailer === 'smtp' && ! self::overSmtp((array) $config->get('mail.mailers.smtp'))) {
            return 'MAIL_URL must start with smtp:// (TLS from the start with port 465): change it or remove the variable.';
        }

        return null;
    }

    /**
     * Whether MAIL_URL, if set, still means SMTP: the framework takes the transport from the URL, `?driver=` included.
     *
     * @param  array<string, mixed>  $smtp
     */
    private static function overSmtp(array $smtp): bool
    {
        if (($smtp['url'] ?? null) === null || $smtp['url'] === '') {
            return true;
        }
        try {
            return ((new ConfigurationUrlParser)->parseConfiguration($smtp)['driver'] ?? null) === 'smtp';
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
