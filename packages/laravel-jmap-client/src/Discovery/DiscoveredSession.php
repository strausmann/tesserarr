<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Discovery;

use Strausmann\JmapClient\JmapSession;

/**
 * What discovery found: the session URL, where it came from, and whether an
 * unauthenticated request already learned how to sign in. A session that
 * answers without accounts (200) or with 401 means "sign in first".
 */
final class DiscoveredSession
{
    public const PACC = 'pacc';

    public const SRV = 'srv';

    public const WELL_KNOWN = 'well-known';

    public const MANUAL = 'manual';

    public function __construct(
        public readonly string $sessionUrl,
        public readonly string $source,
        public readonly bool $signInRequired,
        public readonly ?JmapSession $session = null,
        public readonly ?Challenge $challenge = null,
        public readonly ?string $issuer = null,
    ) {}
}
