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
 * One whole HTTP request of the session whose id is the first argument, through the kernel: session, sign-out check,
 * the door. Reports the status and the session id the answer hands to the browser.
 */
final class VisitSignedIn implements RaceScenario
{
    public function run(array $arguments): mixed
    {
        $name = (string) config('session.cookie');
        $cookie = Crypt::encrypt(CookieValuePrefix::create($name, Crypt::getKey()).$arguments[0], false);
        $request = Request::create(rtrim((string) config('app.url'), '/').'/confirmation/link_identity', 'GET', [], [$name => $cookie], [], ['HTTP_ACCEPT' => 'application/json']);

        $kernel = app(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        $sent = null;
        foreach ($response->headers->getCookies() as $set) {
            if ($set->getName() === $name) {
                $value = (string) Crypt::decrypt((string) $set->getValue(), false);
                $sent = CookieValuePrefix::remove($value);
            }
        }

        return ['status' => $response->getStatusCode(), 'session' => $sent];
    }
}
