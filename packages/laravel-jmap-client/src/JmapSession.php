<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient;

use Strausmann\JmapClient\Exceptions\JmapProtocolError;

/**
 * The session resource (RFC 8620 §2): where to send method calls and
 * uploads, and which account may submit mail. A session without accounts is
 * the answer to a request that did not sign in (Stalwart answers 200 with an
 * empty list): it means "sign in first", not an error.
 */
final class JmapSession
{
    public const CORE = 'urn:ietf:params:jmap:core';

    public const MAIL = 'urn:ietf:params:jmap:mail';

    public const SUBMISSION = 'urn:ietf:params:jmap:submission';

    /**
     * @param  list<string>  $capabilities  of the server
     * @param  array<string, string>  $primaryAccounts  capability => account id
     * @param  list<string>  $accountIds
     */
    public function __construct(
        public readonly string $apiUrl,
        public readonly string $uploadUrl,
        public readonly array $capabilities,
        public readonly array $primaryAccounts,
        public readonly array $accountIds,
    ) {}

    /** @param array<mixed> $json */
    public static function fromArray(array $json): self
    {
        $apiUrl = $json['apiUrl'] ?? null;
        $uploadUrl = $json['uploadUrl'] ?? null;
        if (! is_string($apiUrl) || $apiUrl === '' || ! is_string($uploadUrl) || $uploadUrl === '') {
            throw new JmapProtocolError('session_without_urls');
        }

        $capabilities = is_array($json['capabilities'] ?? null) ? array_map('strval', array_keys($json['capabilities'])) : [];
        $primary = [];
        foreach (is_array($json['primaryAccounts'] ?? null) ? $json['primaryAccounts'] : [] as $capability => $account) {
            if (is_string($account)) {
                $primary[(string) $capability] = $account;
            }
        }
        $accounts = is_array($json['accounts'] ?? null) ? array_map('strval', array_keys($json['accounts'])) : [];

        return new self($apiUrl, $uploadUrl, $capabilities, $primary, $accounts);
    }

    /** No account at all: the request did not sign in. */
    public function signInRequired(): bool
    {
        return $this->accountIds === [];
    }

    /** The account that submits mail, or null when the token or password may not send. */
    public function submissionAccount(): ?string
    {
        if (! in_array(self::SUBMISSION, $this->capabilities, true)) {
            return null;
        }

        return $this->primaryAccounts[self::SUBMISSION] ?? null;
    }

    public function uploadUrlFor(string $accountId): string
    {
        return str_replace('{accountId}', rawurlencode($accountId), $this->uploadUrl);
    }
}
