<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Credentials;

use Illuminate\Http\Client\PendingRequest;
use SensitiveParameter;

/** HTTP Basic with a user name and an app password. */
final class AppPassword implements Credentials
{
    public function __construct(
        #[SensitiveParameter] private readonly string $username,
        #[SensitiveParameter] private readonly string $password,
    ) {}

    public function apply(PendingRequest $request): PendingRequest
    {
        return $request->withBasicAuth($this->username, $this->password);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['username' => '[hidden]', 'password' => '[hidden]'];
    }
}
