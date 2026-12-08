<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

/**
 * Resolves a host name to the addresses a connection could reach (A and
 * AAAA). OidcEndpointPolicy checks each of them before Tesserarr connects;
 * tests bind a resolver of their own.
 */
interface HostResolver
{
    /** @return list<string> the addresses of $host; an empty list when it does not resolve */
    public function resolve(string $host): array;
}
