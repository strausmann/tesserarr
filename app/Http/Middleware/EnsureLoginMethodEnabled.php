<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses the sign-in routes of a method the operator switched off (Spec
 * 9.2) with 403, before anything looks up an account: the answer is the
 * same for every name, so it tells nobody which accounts exist. Runs in the
 * `web` group, keyed by route name, because Fortify registers these routes.
 */
final class EnsureLoginMethodEnabled
{
    /** The routes of each method that start or finish a sign-in. */
    public const ROUTES = [
        'login.store' => LoginMethod::Password,
        'passkey.login-options' => LoginMethod::Passkey,
        'passkey.login' => LoginMethod::Passkey,
    ];

    public function __construct(private readonly LoginMethodSettings $methods) {}

    public function handle(Request $request, Closure $next): Response
    {
        $method = self::ROUTES[(string) $request->route()?->getName()] ?? null;
        if ($method !== null && ! $this->methods->enabled($method)) {
            abort(403, __('auth.method_disabled'));
        }

        return $next($request);
    }
}
