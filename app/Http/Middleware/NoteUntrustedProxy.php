<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Runtime\InstanceRole;
use App\Support\SelfTest\ProxyNotice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Hands the request to ProxyNotice, which decides whether it is a sign of a proxy that TESSERARR_TRUSTED_PROXIES
 * does not name. It does so in `terminate()`, after the answer has gone out: the cache (the database, with the
 * default store) can be slow or down, and a request must never wait for a note. Nothing here changes or fails an
 * answer. Because it runs in `terminate()`, the trusted list has been applied to the request whatever the middleware order.
 *
 * The central instance only: a satellite has no self-test, and its cache is not one to keep a notice in.
 */
final class NoteUntrustedProxy
{
    public function __construct(private readonly ProxyNotice $notice) {}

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
            // A cache that does not answer must not matter to anyone but the self-test, which reports the database.
        }
    }
}
