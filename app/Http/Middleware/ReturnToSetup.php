<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Setup\ReturnPath;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Back to the setup" (task 22a). A page of a setup step is opened with the
 * way back in the address (`?return=/first-run`). The way back is kept in the
 * session while the person works on that page, and the save that works (a
 * redirect without a validation error) goes there instead of to its usual
 * destination. Once.
 *
 * It is kept only for the page that asked: a visit of another page, the setup
 * itself or a stale entry drops it, so a way back never reaches a save the
 * person made somewhere else later. Only a path of this application is
 * accepted (ReturnPath); the page gets nothing else to redirect to.
 *
 * Nothing about this is a permission: the page and the save check theirs as
 * ever.
 */
final class ReturnToSetup
{
    private const KEY = 'setup.return';

    /** Seconds the way back stays valid: long enough to fill in a form, not for the next day. */
    private const LIFETIME = 1800;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || $request->user() === null) {
            return $next($request);
        }
        $session = $request->session();

        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            $this->noteOrDrop($request);

            return $next($request);
        }

        $response = $next($request);
        $kept = $session->get(self::KEY);
        if (! is_array($kept) || ! $response instanceof RedirectResponse || ! in_array($response->getStatusCode(), [302, 303], true)) {
            return $response;
        }
        // A save that did not work goes back to its form, and the way back stays for the next try.
        if ($session->has('errors') && $session->get('errors')->any()) {
            return $response;
        }

        // A redirect back to the page the way back was noted on is a step inside that page (mail discovery,
        // device sign-in, a test mail) or beneath it (the page that shows new recovery codes), not the end of the task: the way back stays for the next request.
        $target = parse_url($response->getTargetUrl(), PHP_URL_PATH);
        $from = $kept['from'] ?? null;
        if (is_string($target) && is_string($from) && ($target = trim($target, '/')) !== '' && ($target === $from || str_starts_with($target, $from.'/'))) {
            return $response;
        }

        $session->forget(self::KEY);
        $to = ReturnPath::parse($kept['to'] ?? null);
        if ($to === null || (int) ($kept['at'] ?? 0) < time() - self::LIFETIME) {
            return $response;
        }

        return redirect($to, $response->getStatusCode());
    }

    private function noteOrDrop(Request $request): void
    {
        $session = $request->session();
        // The proof of a security change is fetched in the background while the form stays open.
        if (str_starts_with($request->path(), 'confirmation/')) {
            return;
        }
        $to = ReturnPath::parse($request->query('return'));

        if ($to !== null) {
            $session->put(self::KEY, ['to' => $to, 'from' => $request->path(), 'at' => time()]);

            return;
        }

        $kept = $session->get(self::KEY);
        // The same page again (a reload after a refused save), or a page beneath it (new recovery codes), keeps it; any other page ends it.
        $from = is_array($kept) ? ($kept['from'] ?? null) : null;
        $path = $request->path();
        if (is_array($kept) && $from !== $path && ! (is_string($from) && str_starts_with($path, $from.'/'))) {
            $session->forget(self::KEY);
        }
    }
}
