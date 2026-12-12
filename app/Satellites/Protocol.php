<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

/**
 * The satellite protocol (Spec 16.2): the versions this central instance
 * speaks. A satellite names its own in every heartbeat; an unsupported one is
 * answered with 426 and `{"supported": [1]}` (and waits fifteen minutes).
 */
final class Protocol
{
    /** @var list<int> */
    public const SUPPORTED = [1];

    /** How long a claimed job may stay without a result before it expires. */
    public const CLAIM_TIMEOUT_SECONDS = 300;
}
