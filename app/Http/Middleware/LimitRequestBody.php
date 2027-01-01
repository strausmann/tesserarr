<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\IncomingRequest;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Second stage of the body limit (the first is Caddy's request_body max_size of 1.25 MiB): 64 KiB for every path and
 * method, and the only larger limits are those a route declares (ADR-0044). It runs before anything that walks or
 * decodes the body.
 *
 * Two uses:
 *  - global, without parameter: applies the limit of the matched route, or the default, before routing runs;
 *  - on a route as "limit.body:<bytes>" or "limit.body:<bytes>,multipart": checks that limit again and, behind the
 *    sign-in of the route, admits a JSON body above the default for decoding (IncomingRequest).
 *
 * Checks, in this order:
 *  - 415 for multipart/form-data on /api/*, /auth/* and the authentication routes in AUTH_ROUTES, unless the route
 *    allows it. PHP parses multipart bodies before the application runs and php://input is then empty, so the stream
 *    check below would measure nothing.
 *  - 411, on a route that allows multipart only, for a body without Content-Length. FrankenPHP hands a chunked
 *    request over with an empty CONTENT_LENGTH and without the Transfer-Encoding header. Elsewhere a missing length
 *    is fine: a body without multipart is bounded by reading it, and bodiless requests often carry no length at all.
 *  - 413 when the declared Content-Length or the bytes actually read exceed the limit; for multipart, the parsed
 *    files and parameters count instead of the (empty) stream. A client that sends more than it declares is cut off
 *    at limit + 1 bytes.
 */
final class LimitRequestBody
{
    public const DEFAULT_LIMIT = 65_536;

    /**
     * Bounds of a body above the default, which only a route with its own limit decodes: nesting, and the number of
     * objects and lists, each of which costs memory of its own. The largest real bodies (500 folders of an index, a
     * job result of 256 KiB) nest a few levels and hold some thousand of them.
     */
    public const MAX_DEPTH = 32;

    public const MAX_CONTAINERS = 20_000;

    /** Entries of all lists and objects together: a flat list of numbers weighs far more decoded than sent. */
    public const MAX_ENTRIES = 100_000;

    public const ALIAS = 'limit.body';

    public const ALLOW_MULTIPART = 'multipart';

    /** @var list<string> */
    private const PATHS = ['api/*', 'auth/*'];

    /**
     * Fortify's authentication endpoints (login, two-factor challenge,
     * password confirmation, passkey options and login). Fortify serves them
     * without a prefix, so they are matched by name. Password reset is not
     * enabled.
     *
     * @var list<string>
     */
    public const AUTH_ROUTES = [
        'login.store',
        'two-factor.login.store',
        'password.confirm.store',
        'passkey.login',
        'passkey.login-options',
        'passkey.registration-options',
    ];

    public function __construct(private readonly Router $router) {}

    public function handle(Request $request, Closure $next, ?string $limit = null, ?string $option = null): Response
    {
        $ownRoute = $limit !== null;
        $scoped = true;

        if (! $ownRoute) {
            $route = $this->matchRoute($request);
            [$limit, $option] = ($route === null ? null : self::ownLimit($route)) ?? [self::DEFAULT_LIMIT, null];
            $scoped = $this->refusesMultipart($request, $route);
        }

        $multipart = $this->isMultipart($request);
        $multipartAllowed = $option === self::ALLOW_MULTIPART;

        if ($scoped && $multipart && ! $multipartAllowed) {
            return self::reject('unsupported_media_type', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        if ($multipartAllowed && $this->lengthMissing($request)) {
            // The route stage answers this, behind the sign-in: a POST without any body has no length either, and a
            // chunked multipart body is to get 411 and not a size measured from what PHP parsed of it.
            if ($ownRoute) {
                return self::reject('length_required', Response::HTTP_LENGTH_REQUIRED);
            }
            if ($multipart) {
                return $next($request);
            }
        }

        if ($this->exceeds($request, (int) $limit, $multipart)) {
            return self::reject('payload_too_large', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        // The web server gives a client 10 s for its body and passes on what arrived by then. Less than the declared
        // length is not a body to act on. PHP reads a multipart body itself, so there is nothing to measure.
        if (! $multipart && $this->shortOfDeclared($request)) {
            return self::reject('incomplete_body', Response::HTTP_BAD_REQUEST);
        }

        // A held body is checked when it is admitted, behind the sign-in.
        if (! $ownRoute && $request->isJson() && ! ($request instanceof IncomingRequest && $request->isHeld())) {
            self::refuseUnreadableJson((string) $request->getContent());
        }

        // Behind the sign-in of the route.
        if ($ownRoute) {
            self::admit($request);
        }

        return $next($request);
    }

    /**
     * Decodes a held JSON body (IncomingRequest) and gives it the trimming it missed. Only behind the sign-in check; the
     * global stage has applied the limit of the route by then. Also called by whatever reads the input before the
     * route stage does (RequireConfirmation).
     */
    public static function admit(Request $request): void
    {
        if ($request instanceof IncomingRequest && $request->isHeld()) {
            if ($request->isJson()) {
                self::refuseUnreadableJson((string) $request->getContent(), self::MAX_DEPTH, self::MAX_CONTAINERS);
            }
            $request->admit();
            app(NormaliseInput::class)->handle($request, static fn (): Response => new Response);
        }
    }

    /**
     * A body sent as JSON that is none would read as empty and act with the default of every field: refused before
     * anything happens. An empty body stays one without fields.
     *
     * @param  positive-int  $depth
     *
     * @throws HttpResponseException
     */
    private static function refuseUnreadableJson(string $content, int $depth = 512, ?int $containers = null): void
    {
        // The whitespace of JSON only: trim() would also take a NUL or a vertical tab off, which the decoder does not, so
        // the check reads the text the decoder reads.
        $first = ltrim($content, " \t\r\n");
        if ($first === '') {
            return;
        }
        if (($first[0] !== '{' && $first[0] !== '[') || ! json_validate($content, $depth)) {
            throw new HttpResponseException(self::reject('invalid_json', Response::HTTP_BAD_REQUEST));
        }
        if ($containers !== null) {
            // Brackets inside strings do not count: take the strings out first.
            $bare = preg_replace('/"(?>[^"\\\\]++|\\\\.)*+"/', '', $content);
            if ($bare === null || substr_count($bare, '{') + substr_count($bare, '[') > $containers || substr_count($bare, ',') > self::MAX_ENTRIES) {
                throw new HttpResponseException(self::reject('json_too_complex', Response::HTTP_BAD_REQUEST));
            }
        }
    }

    private static function reject(string $error, int $status): Response
    {
        return response()->json(['error' => $error], $status);
    }

    private function lengthMissing(Request $request): bool
    {
        if (str_contains(strtolower((string) $request->headers->get('Transfer-Encoding', '')), 'chunked')) {
            return true;
        }

        return ! is_numeric(self::declaredLength($request));
    }

    /**
     * Symfony's HeaderBag holds CONTENT_LENGTH from the server variables as
     * the Content-Length header, so both sources are covered.
     */
    private static function declaredLength(Request $request): ?string
    {
        return $request->headers->get('Content-Length');
    }

    private function shortOfDeclared(Request $request): bool
    {
        $declared = self::declaredLength($request);

        return is_numeric($declared) && (int) $declared > 0 && strlen((string) $request->getContent()) < (int) $declared;
    }

    private function isMultipart(Request $request): bool
    {
        return str_starts_with(strtolower((string) $request->headers->get('Content-Type', '')), 'multipart/');
    }

    private function exceeds(Request $request, int $limit, bool $multipart): bool
    {
        $declared = self::declaredLength($request);

        if (is_numeric($declared) && (int) $declared > $limit) {
            return true;
        }

        // Only multipart is parsed by PHP itself; JSON and form bodies are
        // measured by their raw bytes, never re-encoded (that inflates them).
        if ($multipart) {
            return $this->parsedSize($request) > $limit;
        }

        $stream = $request->getContent(true);
        $read = 0;

        while (! feof($stream) && $read <= $limit) {
            $chunk = fread($stream, 8192);

            if ($chunk === false) {
                break;
            }

            $read += strlen($chunk);
        }

        return $read > $limit;
    }

    /**
     * Size of what PHP parsed out of a multipart body: uploaded files plus
     * the form fields, encoded as they would travel.
     */
    private function parsedSize(Request $request): int
    {
        $size = strlen(http_build_query($request->request->all()));

        $files = $request->files->all();

        array_walk_recursive($files, function ($file) use (&$size): void {
            if ($file instanceof UploadedFile) {
                $size += (int) $file->getSize();
            }
        });

        return $size;
    }

    private function refusesMultipart(Request $request, ?Route $route): bool
    {
        return $request->is(...self::PATHS)
            || ($route !== null && in_array($route->getName(), self::AUTH_ROUTES, true));
    }

    private function matchRoute(Request $request): ?Route
    {
        try {
            return $this->router->getRoutes()->match($request);
        } catch (HttpException) {
            return null;
        }
    }

    /**
     * The limit a route declares, with its option.
     *
     * @return array{int, string|null}|null
     */
    public static function ownLimit(Route $route): ?array
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, self::ALIAS.':')) {
                $parameters = explode(',', substr($middleware, strlen(self::ALIAS) + 1));

                return [(int) $parameters[0], $parameters[1] ?? null];
            }
        }

        return null;
    }
}
