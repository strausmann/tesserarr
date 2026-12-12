<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

/** The answer of one poll: still waiting (with when to ask next), or the tokens. */
final class DevicePoll
{
    private function __construct(
        public readonly DeviceAuthorization $authorization,
        public readonly ?TokenSet $tokens,
    ) {}

    public static function pending(DeviceAuthorization $authorization): self
    {
        return new self($authorization, null);
    }

    public static function complete(DeviceAuthorization $authorization, TokenSet $tokens): self
    {
        return new self($authorization, $tokens);
    }

    public function isComplete(): bool
    {
        return $this->tokens !== null;
    }
}
