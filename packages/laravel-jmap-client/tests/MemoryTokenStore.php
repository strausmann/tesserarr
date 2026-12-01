<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Tests;

use Strausmann\JmapClient\Auth\TokenSet;
use Strausmann\JmapClient\Auth\TokenStore;

/** A token store in memory that counts what happens inside its lock. */
final class MemoryTokenStore implements TokenStore
{
    /** @var array<string, TokenSet> */
    public array $tokens = [];

    /** @var list<string> */
    public array $reauth = [];

    public int $depth = 0;

    public int $maxDepth = 0;

    /** @var list<string> refresh tokens in the order they were saved */
    public array $saved = [];

    /**
     * Runs once, when the lock is taken and before the caller's critical
     * section: what another process did while this one waited for the lock.
     *
     * @var (callable(): void)|null
     */
    public $whileWaiting = null;

    public function current(string $account): ?TokenSet
    {
        return $this->tokens[$account] ?? null;
    }

    public function save(string $account, TokenSet $tokens): void
    {
        $this->tokens[$account] = $tokens;
        $this->saved[] = (string) $tokens->refreshToken;
    }

    public function markReauthRequired(string $account): void
    {
        $this->reauth[] = $account;
        unset($this->tokens[$account]);
    }

    public function lock(string $account, callable $critical): mixed
    {
        if ($this->whileWaiting !== null) {
            $competitor = $this->whileWaiting;
            $this->whileWaiting = null;
            $competitor();
        }
        $this->depth++;
        $this->maxDepth = max($this->maxDepth, $this->depth);
        try {
            return $critical();
        } finally {
            $this->depth--;
        }
    }
}
