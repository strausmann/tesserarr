<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses text that is no UTF-8 with 422, before anything reads it. Such bytes (`?q=%FF%FE`) otherwise reach a
 * database query or a JSON answer and end as a server error. The query string and the path are looked at as they
 * came in (the trimming middleware has already rewritten the parsed values by now); the parsed input covers form
 * fields. A JSON body with such bytes does not parse and is empty for the validation anyway.
 */
final class RejectInvalidUtf8
{
    public const ERROR = 'invalid_encoding';

    public function handle(Request $request, Closure $next): Response
    {
        $raw = [
            rawurldecode((string) $request->server->get('QUERY_STRING', '')),
            rawurldecode($request->getPathInfo()),
        ];

        if (! $this->valid($raw) || ! $this->valid($request->request->all())) {
            return response()->json(['error' => self::ERROR], 422);
        }

        return $next($request);
    }

    private function valid(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (! $this->valid((string) $key) || ! $this->valid($item)) {
                    return false;
                }
            }

            return true;
        }

        return ! is_string($value) || mb_check_encoding($value, 'UTF-8');
    }
}
