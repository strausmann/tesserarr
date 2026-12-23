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

/**
 * Hands the request to ProxyNotice, which decides whether it is a sign of a proxy that TESSERARR_TRUSTED_PROXIES
 * does not name. Never changes the answer and never fails it: whatever the cache does, the request goes on.
 *
 * The central instance only: a satellite has no self-test, and its cache is not one to keep a notice in.
 */
final class NoteUntrustedProxy
{
    public function __construct(private readonly ProxyNotice $notice) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (app(InstanceRole::class) === InstanceRole::Central) {
            try {
                $this->notice->note($request);
            } catch (\Throwable) {
                // A cache that does not answer must not take the page down; the self-test reports the database.
            }
        }

        return $next($request);
    }
}
