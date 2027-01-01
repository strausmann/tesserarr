<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The framework's trimming and empty-to-null, as one step: they walk the whole input, so they run behind the body
 * limit, and once more for a body the limit of a route admits later (LimitRequestBody). Their exceptions are still set
 * with trimStrings() and convertEmptyStringsToNull() in bootstrap/app.php.
 */
final class NormaliseInput
{
    public function __construct(
        private readonly TrimStrings $trim,
        private readonly ConvertEmptyStringsToNull $emptyToNull,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $this->trim->handle($request, fn (Request $trimmed) => $this->emptyToNull->handle($trimmed, $next));
    }
}
