<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail\Transport;

use App\Mail\MailAccount;
use App\Mail\MailAccountTokenStore;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Strausmann\JmapClient\Auth\TokenEndpoint;
use Strausmann\JmapClient\Auth\TokenRefresher;
use Strausmann\JmapClient\Credentials\AppPassword;
use Strausmann\JmapClient\Credentials\BearerToken;
use Strausmann\JmapClient\Credentials\Credentials;
use Strausmann\JmapClient\Discovery\HostGuard;
use Strausmann\JmapClient\Exceptions\JmapException;
use Strausmann\JmapClient\JmapClient;
use Strausmann\JmapClient\JmapTransportException;
use Strausmann\JmapClient\SendLedger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\RawMessage;

/**
 * The mail transport `tesserarr` (config/mail.php, the default mailer): sends
 * over the account the operator set up in the interface (mail_accounts),
 * SMTP or JMAP. The account is read for every message, so a change on the
 * settings page holds for the next mail in every worker; nothing is kept.
 *
 * A JMAP account signed in with OAuth gets its access token from the
 * refresher, which renews it under a lock. When the account needs a new
 * sign-in the mail fails (reauth_required); it never falls back to another
 * transport. No transport log is written (Spec 16.16: mail transport log
 * off): the SMTP transport gets no logger and no dispatcher, and a failure
 * leaves as a TransportException that names its class and code only.
 */
final class AccountTransport extends AbstractTransport
{
    public function __construct(
        private readonly Factory $http,
        private readonly MailAccountTokenStore $tokens,
        private readonly Container $container,
        private readonly SendLedger $ledger,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $account = MailAccount::current();
        if (! $account->isReady()) {
            throw new TransportException($account->state === MailAccount::REAUTH_REQUIRED
                ? 'The mail account needs a new sign-in (reauth_required).'
                : 'No mail account is set up (mail_not_configured).');
        }

        if ($account->transport === MailAccount::JMAP) {
            // The time of one send starts here: a token refresh and the wait for its lock count against it (JmapClient::SEND_BUDGET).
            // Making the client (it refreshes the token) and the send are one step: whatever a server said in either
            // leaves as the classified exception and nothing else.
            $started = microtime(true);
            try {
                $id = $this->jmapClient($account, $started)->sendMessage($message->toString(), $message->getEnvelope());
            } catch (JmapException $failed) {
                throw JmapTransportException::from($failed);
            } catch (QueryException $failed) {
                // Nothing was sent. The text of the database (it holds the statement) is never passed on.
                throw new TransportException(match ($failed->getCode()) {
                    // Another worker held the lock of the refresh for too long (MailAccountTokenStore::LOCK_WAIT).
                    '55P03' => 'The token refresh waited too long for another refresh (token_lock_timeout).',
                    default => 'A database error stopped the mail before it was sent (database_failed).',
                });
            }
            $message->setMessageId($id);

            return;
        }

        try {
            $sent = $this->overSmtp($account, $message->getOriginalMessage(), $message->getEnvelope());
        } catch (TransportExceptionInterface $failed) {
            // The SMTP answer may name the recipient: only the class and the code.
            throw new TransportException(sprintf('SMTP delivery failed (%s, code %d).', $failed::class, $failed->getCode()), (int) $failed->getCode());
        }
        if ($sent !== null) {
            $message->setMessageId($sent->getMessageId());
        }
    }

    /** The delivery over SMTP, within the time limit of the job that sends. */
    public function overSmtp(MailAccount $account, RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $smtp = $this->smtp($account);

        return $this->endedByTheAlarm(fn (): ?SentMessage => $smtp->send($message, $envelope));
    }

    /**
     * Runs $send so that the time limit of the queue job holds. The SMTP client has a timeout per read only, and a
     * server that answers byte by byte keeps PHP inside one read: a signal handler written in PHP, the one of the
     * queue worker among them, does not run before that read returns. With the default action the alarm ends the
     * process at once; the worker is started again, the job is tried again after `retry_after`, and when its
     * attempts are used up the queue gives it up with its one entry. Without a handler there is no alarm to honour.
     *
     * @template T
     *
     * @param  Closure(): T  $send
     * @return T
     */
    private function endedByTheAlarm(Closure $send): mixed
    {
        $handler = function_exists('pcntl_signal_get_handler') ? pcntl_signal_get_handler(SIGALRM) : null;
        if (! is_callable($handler)) {
            return $send();
        }
        pcntl_signal(SIGALRM, SIG_DFL);
        try {
            return $send();
        } finally {
            pcntl_signal(SIGALRM, $handler);
        }
    }

    public function smtp(MailAccount $account): EsmtpTransport
    {
        $implicit = $account->smtp_encryption === 'tls';
        $smtp = new EsmtpTransport((string) $account->smtp_host, (int) ($account->smtp_port ?? ($implicit ? 465 : 587)), $implicit);
        $signsIn = $account->smtp_username !== null && $account->smtp_username !== '';
        // "If offered" may send a mail in plain text when the server has no
        // STARTTLS; the user name and the password never: with a sign-in,
        // STARTTLS is required.
        $smtp->setRequireTls($account->smtp_encryption === 'starttls' || ($account->smtp_encryption === 'auto' && $signsIn));
        $stream = $smtp->getStream();
        if (method_exists($stream, 'setTimeout')) {
            $stream->setTimeout(JmapClient::TIMEOUT);
        }
        if ($signsIn) {
            $smtp->setUsername($account->smtp_username);
            $smtp->setPassword((string) $account->smtp_password);
        }

        return $smtp;
    }

    /** @param float|null $started when the send of the message began (microtime): what is left of the budget is the client's */
    public function jmapClient(MailAccount $account, ?float $started = null): JmapClient
    {
        $credentials = $this->credentials($account);

        return new JmapClient(
            $this->http,
            (string) $account->jmap_session_url,
            $credentials,
            $this->guard(),
            JmapClient::TIMEOUT,
            $started === null ? JmapClient::SEND_BUDGET : max(0.0, JmapClient::SEND_BUDGET - (microtime(true) - $started)),
            $this->ledger,
        );
    }

    private function credentials(MailAccount $account): Credentials
    {
        return match ($account->jmap_auth) {
            'password' => new AppPassword((string) $account->jmap_username, (string) $account->jmap_secret),
            'token' => new BearerToken((string) $account->jmap_secret),
            default => new BearerToken((new TokenRefresher(new TokenEndpoint($this->http, $this->guard()), $this->tokens->forGrant($account->grant())))
                ->accessToken((string) $account->id, (string) $account->authorizationServer()?->tokenEndpoint, (string) $account->oauth_client_id)),
        };
    }

    /** Read for each message: the operator may allow private hosts at any time. */
    private function guard(): HostGuard
    {
        return $this->container->make(HostGuard::class);
    }

    public function __toString(): string
    {
        return 'tesserarr';
    }
}
