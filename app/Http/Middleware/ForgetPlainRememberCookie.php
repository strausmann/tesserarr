<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Identity\HostSessionGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/** Over https the "remember me" cookie of the former name is no longer read (HostSessionGuard): it goes. */
final class ForgetPlainRememberCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        if ($guard instanceof HostSessionGuard && HostSessionGuard::isHostOnly()
            && $request->cookies->has($guard->plainRecallerName())) {
            Cookie::queue(Cookie::forget($guard->plainRecallerName()));
        }

        return $next($request);
    }
}
