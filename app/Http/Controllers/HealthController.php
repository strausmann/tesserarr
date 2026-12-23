<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * The health check /up (Dockerfile HEALTHCHECK, proxies, uptime monitors): 200 when the listeners of
 * DiagnosingHealth find nothing wrong (CheckDatabaseHealth), 500 when one throws.
 *
 * Replaces the framework's page, which loads fonts from other hosts and writes an inline style: under the
 * policy of ADR-0023 a browser opening /up would see four blocked requests. This answer is plain text, so it
 * gets the data policy, and it never names the reason: the log has it.
 */
final class HealthController
{
    public function __invoke(): Response
    {
        try {
            Event::dispatch(new DiagnosingHealth);
        } catch (Throwable $e) {
            report($e);

            return response('unhealthy', 500, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store, private']);
        }

        return response('ok', 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store, private']);
    }
}
