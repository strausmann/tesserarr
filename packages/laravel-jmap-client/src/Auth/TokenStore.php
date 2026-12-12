<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

/**
 * Where the application keeps the tokens of a mail account (encrypted).
 *
 * lock() runs $critical with the account locked against every other process
 * (a database advisory lock, for instance) and returns its result. The
 * refresher reads the tokens again inside the lock: refresh tokens rotate,
 * and a second process that used the token the first one has just replaced
 * would revoke the whole grant.
 */
interface TokenStore
{
    public function current(string $account): ?TokenSet;

    public function save(string $account, TokenSet $tokens): void;

    /** The refresh token was refused: the account must be signed in again. */
    public function markReauthRequired(string $account): void;

    /**
     * @template T
     *
     * @param  callable(): T  $critical
     * @return T
     */
    public function lock(string $account, callable $critical): mixed;
}
