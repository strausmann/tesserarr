<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Satellites\Protocol;
use App\Satellites\Satellite;
use App\Satellites\SatelliteView;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The satellites page (task 18, Satellites.dc.html): the registered satellites
 * with their state, the last job and the media shares behind them. Needs
 * `satellites.manage` (route `can:`). Registering, probing and revoking go
 * through the session API (Api\App\SatelliteController): the token of a new
 * satellite is shown once, in one JSON answer, and is no page prop.
 *
 * The props list the fields the page shows (SatelliteView), never the model.
 */
final class SatelliteController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/Satellites', [
            'satellites' => SatelliteView::many(
                Satellite::query()->orderByRaw('revoked_at is not null')->orderByRaw('lower(name)')->get(),
                now(),
            ),
            'central_url' => rtrim((string) config('app.url'), '/'),
            'version' => (string) config('app.version'),
            'protocols' => Protocol::SUPPORTED,
        ]);
    }
}
