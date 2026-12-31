<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Runtime\InstanceRole;
use App\Support\SelfTest\HttpsNotice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Hands the request to HttpsNotice after the answer has gone out (`terminate()`, as NoteUntrustedProxy does): a
 * slow or missing cache never delays or fails a request. The central instance only.
 */
final class NoteInsecureRequest
{
    public function __construct(private readonly HttpsNotice $notice) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (app(InstanceRole::class) !== InstanceRole::Central) {
            return;
        }

        try {
            $this->notice->note($request);
        } catch (Throwable) {
            // The self-test reports the database; a note is not worth more.
        }
    }
}
