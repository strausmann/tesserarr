<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Database\ConnectionInterface;
use Strausmann\JmapClient\Auth\TokenSet;
use Strausmann\JmapClient\Auth\TokenStore;
use Strausmann\JmapClient\Exceptions\ReauthRequired;

/**
 * The OAuth tokens of the sending account, encrypted in mail_accounts. The
 * lock is a transaction-scoped PostgreSQL advisory lock per account: a queue
 * worker and a test mail from the page renew the rotating refresh token one
 * after the other, and the second reads what the first saved. The settings
 * page writes the account under the same lock (MailSetup).
 *
 * A store bound to a grant (forGrant) belongs to one read of the account: when
 * the account was replaced or removed meanwhile, current() refuses with
 * MailAccountChanged instead of handing out the new account's tokens, so
 * they never reach the server or token endpoint of the old one.
 */
final class MailAccountTokenStore implements TokenStore
{
    /** Seconds a refresh waits for the lock of the token. */
    public const LOCK_WAIT = 10;

    private ?string $grant = null;

    public function __construct(private readonly ConnectionInterface $db) {}

    /** The store for the tokens of $grant (MailAccount::grant()). */
    public function forGrant(string $grant): self
    {
        $bound = clone $this;
        $bound->grant = $grant;

        return $bound;
    }

    public function current(string $account): ?TokenSet
    {
        $row = MailAccount::query()->find((int) $account);
        if ($this->grant !== null && ($row === null || ! hash_equals($this->grant, $row->grant()))) {
            throw new MailAccountChanged;
        }

        return $row?->tokens();
    }

    public function save(string $account, TokenSet $tokens): void
    {
        MailAccount::query()->whereKey((int) $account)->firstOrFail()->forceFill([
            'oauth_access_token' => $tokens->accessToken,
            'oauth_refresh_token' => $tokens->refreshToken,
            'oauth_expires_at' => $tokens->expiresAt,
            'state' => MailAccount::READY,
        ])->save();
    }

    public function markReauthRequired(string $account): void
    {
        MailAccount::query()->whereKey((int) $account)->first()?->forceFill([
            'oauth_access_token' => null,
            'oauth_refresh_token' => null,
            'oauth_expires_at' => null,
            'state' => MailAccount::REAUTH_REQUIRED,
        ])->save();
    }

    /**
     * A refused refresh is committed, not rolled back: the mark
     * reauth_required must stay when ReauthRequired leaves the lock.
     *
     * @template T
     *
     * @param  callable(): T  $critical
     * @return T
     */
    public function lock(string $account, callable $critical): mixed
    {
        $refused = null;
        $result = $this->db->transaction(function () use ($account, $critical, &$refused) {
            // A refresh that waits longer than this for another one fails the attempt (nothing was sent yet): the time
            // of one send is bounded (JmapClient::SEND_BUDGET), the wait for this lock counts against it.
            $this->db->select("select set_config('lock_timeout', ?, true)", [(string) (self::LOCK_WAIT * 1000)]);
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['mail_account:'.$account]);

            try {
                return $critical();
            } catch (ReauthRequired $e) {
                $refused = $e;

                return null;
            }
        });

        if ($refused !== null) {
            throw $refused;
        }

        /** @var T $result */
        return $result;
    }
}
