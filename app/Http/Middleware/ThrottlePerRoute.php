<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * `throttle:<attempts>,<minutes>` with a counter of its own for each route of a signed-in person.
 *
 * The framework keys the counter of a signed-in person by the person alone, so every route written
 * `throttle:N,M` shares one counter: thirty polls of a Plex pin (`throttle:60,1`) used up the twenty tries of
 * `satellites.store` (`throttle:20,1`) that the person had not made yet, and the registration answered 429 "Too
 * Many Attempts" while its own limit was at zero use. Seen in the e2e run of PR 281 (the response carried
 * `X-RateLimit-Limit: 20`, `Remaining: 0`, though the page had registered nothing for a minute).
 *
 * A signed-in person now has one counter per route (its name, else its pattern). A visitor without a session
 * keeps the framework's key, the address: the routes that guess something (invitation, confirmation, sign-in
 * factors) keep sharing what an address may try, so a second route is no second chance. Named limiters
 * (`throttle:confirmation-guess`) choose their own keys and are not touched.
 */
final class ThrottlePerRoute extends ThrottleRequests
{
    /** @param  Request  $request */
    protected function resolveRequestSignature($request): string
    {
        $signature = parent::resolveRequestSignature($request);

        if ($request->user() === null) {
            return $signature;
        }

        $route = $request->route();

        return hash('sha256', $signature.'|'.($route?->getName() ?? $route?->uri() ?? ''));
    }
}
