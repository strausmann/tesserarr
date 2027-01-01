<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * One whole JSON request through the kernel, of the session whose id is the first argument: method, path, and for a
 * POST the CSRF token and the body as JSON. Reports the status and the session id the answer hands to the browser.
 */
final class SessionRequest implements RaceScenario
{
    public function run(array $arguments): mixed
    {
        [$id, $method, $path] = $arguments;
        $name = (string) config('session.cookie');
        $cookie = Crypt::encrypt(CookieValuePrefix::create($name, Crypt::getKey()).$id, false);
        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $arguments[3] ?? ''];
        $request = Request::create(rtrim((string) config('app.url'), '/').$path, $method, [], [$name => $cookie], [], $server, $arguments[4] ?? null);

        $kernel = app(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        $sent = null;
        foreach ($response->headers->getCookies() as $set) {
            if ($set->getName() === $name) {
                $sent = CookieValuePrefix::remove((string) Crypt::decrypt((string) $set->getValue(), false));
            }
        }

        return ['status' => $response->getStatusCode(), 'session' => $sent];
    }
}
