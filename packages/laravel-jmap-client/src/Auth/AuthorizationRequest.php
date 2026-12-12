<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

use SensitiveParameter;

/** A started authorization code request: where to send the person, and what to check on return. */
final class AuthorizationRequest
{
    public function __construct(
        public readonly string $url,
        #[SensitiveParameter] public readonly string $state,
        #[SensitiveParameter] public readonly string $codeVerifier,
        public readonly string $redirectUri,
    ) {}

    /** @return array<string, string> */
    public function toArray(): array
    {
        return ['url' => $this->url, 'state' => $this->state, 'code_verifier' => $this->codeVerifier, 'redirect_uri' => $this->redirectUri];
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self((string) ($data['url'] ?? ''), (string) ($data['state'] ?? ''), (string) ($data['code_verifier'] ?? ''), (string) ($data['redirect_uri'] ?? ''));
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['url' => $this->url, 'state' => '[hidden]', 'codeVerifier' => '[hidden]'];
    }
}
