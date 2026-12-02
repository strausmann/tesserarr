<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use RuntimeException;

/**
 * An address of an OIDC provider that Tesserarr does not connect to (not
 * https, user info in it, a private address without TESSERARR_OIDC_PRIVATE_HOSTS,
 * a host that does not resolve). The reason is a fixed word; the message
 * names no address, so it can be shown and logged.
 */
final class ProviderAddressRefused extends RuntimeException
{
    public const NOT_HTTPS = 'not_https';

    public const MALFORMED = 'malformed';

    public const PRIVATE_ADDRESS = 'private_address';

    public const UNRESOLVED = 'unresolved';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('The address of the OIDC provider is refused: '.$reason.'.');
    }
}
