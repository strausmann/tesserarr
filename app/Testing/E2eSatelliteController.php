<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Testing;

use App\Http\Controllers\Controller;
use App\Runtime\E2eImage;
use App\Satellites\Satellite;
use Illuminate\Http\JsonResponse;

/**
 * Makes sure the satellite "Keller" of the artboards exists and has just reported, for a browser test of the start
 * page and the status page. Registering one through the interface asks for a confirmation and hands out a token that
 * the test would have to keep; this route makes the row only, with no token, so nothing can sign in as it.
 *
 * Part of the e2e image only (see App\Runtime\E2eImage). The marker is checked again here, so the route does nothing
 * even if it were registered by mistake.
 */
final class E2eSatelliteController extends Controller
{
    public function __invoke(): JsonResponse
    {
        abort_unless(E2eImage::enabled(), 404);

        $satellite = Satellite::query()->firstOrNew(['name' => 'Keller']);
        $satellite->forceFill(['version' => '0.1.0', 'last_seen_at' => now(), 'revoked_at' => null])->save();

        return response()->json(['id' => $satellite->id], 200, ['Cache-Control' => 'no-store, private']);
    }
}
