<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use Psr\Http\Client\ClientInterface;

/**
 * The HTTP client every request to an OIDC provider goes through (discovery,
 * keys, tokens). Production binds GuardedOidcClient (OidcEndpointPolicy);
 * tests bind a fake provider.
 */
interface OidcHttpClient extends ClientInterface {}
