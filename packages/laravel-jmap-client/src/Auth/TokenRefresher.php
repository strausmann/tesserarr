<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

use Strausmann\JmapClient\Exceptions\OAuthFailed;
use Strausmann\JmapClient\Exceptions\ReauthRequired;

/**
 * Hands out a valid access token, renewing it shortly before it expires.
 *
 * Refresh tokens rotate (each refresh answers a new one), and Stalwart
 * revokes the whole grant when a replaced refresh token comes back. So the
 * renewal happens inside the store's lock, the tokens are read again inside
 * it (a process that waited finds the fresh ones and does not refresh), and
 * the new refresh token is saved before the access token is used. A refused
 * refresh (`invalid_grant`) marks the account and is never retried.
 */
final class TokenRefresher
{
    /** Renew when less than this many seconds are left. */
    public const MARGIN = 120;

    public function __construct(
        private readonly TokenEndpoint $endpoint,
        private readonly TokenStore $store,
    ) {}

    public function accessToken(string $account, string $tokenEndpoint, string $clientId): string
    {
        return $this->store->lock($account, function () use ($account, $tokenEndpoint, $clientId): string {
            $tokens = $this->store->current($account);
            if ($tokens === null) {
                throw new ReauthRequired;
            }
            if (! $tokens->expiresWithin(self::MARGIN)) {
                return $tokens->accessToken;
            }
            if ($tokens->refreshToken === null) {
                $this->store->markReauthRequired($account);

                throw new ReauthRequired;
            }

            [$status, $json] = $this->endpoint->post($tokenEndpoint, [
                'grant_type' => 'refresh_token',
                'refresh_token' => $tokens->refreshToken,
                'client_id' => $clientId,
            ], 'the token refresh');

            if ($status !== 200) {
                $error = TokenEndpoint::error($json, $status);
                if ($error === 'invalid_grant') {
                    $this->store->markReauthRequired($account);

                    throw new ReauthRequired;
                }

                throw new OAuthFailed($error, 'the token refresh');
            }

            $fresh = TokenSet::fromResponse($json, $tokens->refreshToken);
            $this->store->save($account, $fresh);

            return $fresh->accessToken;
        });
    }
}
