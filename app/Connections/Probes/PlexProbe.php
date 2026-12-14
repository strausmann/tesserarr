<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Probes;

use App\Connections\ConnectionKind;
use Illuminate\Http\Client\Response;

/**
 * The version of a Plex Media Server (task 19): `GET /` with the token in the
 * `X-Plex-Token` header (never the query: a query ends up in logs). The root
 * needs the token, so a 401 here means the token is no longer valid, which the
 * connection shows as `reauth_required`.
 */
final class PlexProbe extends HttpProbe
{
    protected function kind(): ConnectionKind
    {
        return ConnectionKind::Plex;
    }

    protected function versionOf(Response $response): mixed
    {
        $body = $response->json();
        $container = is_array($body) ? ($body['MediaContainer'] ?? null) : null;

        return is_array($container) ? ($container['version'] ?? null) : null;
    }
}
