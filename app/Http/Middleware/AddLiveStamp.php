<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Broadcasting\LiveStamp;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the stamp of the last announcement to an accepted channel authorisation (/broadcasting/auth), so the page can
 * tell whether something was announced between its being read and its subscription (App\Broadcasting\LiveStamp).
 * A refusal is left as it is: it carries nothing.
 */
final class AddLiveStamp
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response instanceof JsonResponse && $response->isSuccessful()) {
            $data = $response->getData(true);
            if (is_array($data)) {
                $response->setData([...$data, 'stamp' => LiveStamp::current()]);
            }
        }

        return $response;
    }
}
