<?php

declare(strict_types=1);

use App\Http\Middleware\AccessLog;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\AddVersionHeader;
use App\Http\Middleware\EnsureLoginMethodEnabled;
use App\Http\Middleware\ForgetPlainRememberCookie;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HideUnseenAccounts;
use App\Http\Middleware\LimitRequestAddress;
use App\Http\Middleware\LimitRequestBody;
use App\Http\Middleware\LimitSatelliteAuthFailures;
use App\Http\Middleware\LimitTokenPathByAddress;
use App\Http\Middleware\NormaliseInput;
use App\Http\Middleware\NoteInsecureRequest;
use App\Http\Middleware\NoteUntrustedProxy;
use App\Http\Middleware\OwnOriginReferer;
use App\Http\Middleware\RefuseForeignRequestWithoutSession;
use App\Http\Middleware\RejectInvalidUtf8;
use App\Http\Middleware\RequireAppHeader;
use App\Http\Middleware\RequireConfirmation;
use App\Http\Middleware\ReturnToSetup;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SignOutLockedAccount;
use App\Http\Throttle\AddressThrottle;
use App\Http\TrustedHosts;
use App\Mfa\EnsureMfaSatisfied;
use App\Mfa\KeepRequiredSecondFactor;
use App\Providers\AppServiceProvider;
use App\Runtime\InstanceRole;
use App\Runtime\RoleBoot;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Inertia\Inertia;
use Webauthn\Exception\WebauthnException;

return Application::configure(basePath: dirname(__DIR__))
    // The role is resolved once, after .env is loaded (AppServiceProvider,
    // RoleBoot::apply); routes and channels read it from the container.
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        then: fn () => RoleBoot::routes(app(InstanceRole::class)),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance']);

        // A satellite's result carries file names as they are on disk: no trimming, and an empty
        // string (the root folder's path) stays an empty string.
        // The same for the requests that carry a folder path of the index (task 21): a folder may be named
        // " Padded " or "   ", and "" is the whole share, not a missing value.
        $keepsPaths = fn (Request $request): bool => $request->is(
            'api/v1/catalog/*',
            'api/v1/app/catalog/*',
            'api/v1/app/shares/*/grants',
            'api/v1/app/shares/*/grants/bulk',
            'api/v1/app/shares/*/rescan',
            // The folders of a Plex server (task 22b) keep the spaces of their names; the share name is trimmed in the controller.
            'api/v1/app/media-shares/plex/*',
        );
        $middleware->trimStrings(except: [fn (Request $request): bool => $request->is('api/v1/satellite/*'), $keepsPaths]);
        $middleware->convertEmptyStringsToNull(except: [fn (Request $request): bool => $request->is('api/v1/satellite/*'), $keepsPaths]);

        // Only the host of APP_URL (plus loopback and TESSERARR_TRUSTED_HOSTS);
        // a forged Host header is refused (task 8a). Laravel skips the check
        // in the local and testing environments.
        $middleware->trustHosts(at: fn () => TrustedHosts::patterns(), subdomains: false);

        // The version of the running build on every answer of the application: pages, Inertia, /api/v1/app and
        // /api/v1 (lib/updates.svelte.ts compares it with the bundle). Outside the framework's and our own checks, so
        // an answer refused early (maintenance, host, body size, encoding) names it too. Prepended before the security
        // headers and AccessLog, which end up in front of it.
        $middleware->prepend(AddVersionHeader::class);
        // The security headers (ADR-0023) wrap everything below: a refused host, a 404 without a route, an error page.
        // Prepended before AccessLog, which must stay first.
        $middleware->prepend(AddSecurityHeaders::class);
        // First, so it also logs responses that later middleware short-circuits.
        $middleware->prepend(AccessLog::class);
        // The body limit takes the place of the framework's trimming, and the two walks over the whole input follow it
        // (NormaliseInput): nothing reads or rewrites a body before its size is checked (ADR-0044).
        $middleware->replace(TrimStrings::class, LimitRequestBody::class);
        $middleware->replace(ConvertEmptyStringsToNull::class, NormaliseInput::class);
        // Bounds the address and the Referer, which the session keeps.
        $middleware->append(LimitRequestAddress::class);
        // Before anything can redirect back: the Referer of another origin is not a page to go back to.
        $middleware->append(OwnOriginReferer::class);
        // Text that is no UTF-8 is refused with 422 before a query or an answer reads it.
        $middleware->append(RejectInvalidUtf8::class);
        // Counts the requests of a reverse proxy that TESSERARR_TRUSTED_PROXIES does not name (self-test check "proxy").
        $middleware->append(NoteUntrustedProxy::class);
        // Notes requests that arrive as http although APP_URL is https (self-test check "https").
        $middleware->append(NoteInsecureRequest::class);

        // The limit of a route admits a held body (IncomingRequest): behind the sign-in, the throttle and the permission
        // check of the route (ADR-0044).
        $middleware->appendToPriorityList(Authorize::class, LimitRequestBody::class);

        // The language is chosen as soon as the session is there, before anything that words a refusal: the sign-in
        // check, the rate limit and the confirmation check would otherwise answer in the default language.
        $middleware->appendToPriorityList(ShareErrorsFromSession::class, SetLocale::class);

        $middleware->alias([
            // The framework's throttle, keyed by an HMAC of the address for a guest (ADR-0024, point 4).
            'throttle' => AddressThrottle::class,
            LimitRequestBody::ALIAS => LimitRequestBody::class,
            RequireConfirmation::ALIAS => RequireConfirmation::class,
        ]);

        // ADR-0007: two paths, each with exactly one sign-in check.
        //
        // The session path (/api/v1/app/*) for the web interface: the session
        // cookie and nothing else (auth:web; a bearer token is never read
        // here), then the app's own header (403 missing_app_header) and the
        // CSRF token on top of SameSite.
        $middleware->group('session-api', [
            // Before a session starts: another site's request without one gets none (see the class).
            RefuseForeignRequestWithoutSession::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            'auth:web',
            SignOutLockedAccount::class,
            // As on the pages: no session API for an account held at the MFA door (403 mfa_required).
            EnsureMfaSatisfied::class,
            RequireAppHeader::class,
            ValidateCsrfToken::class,
            SubstituteBindings::class,
            SetLocale::class,
            // Every route with `{user}` (ADR-0038).
            HideUnseenAccounts::class,
        ]);

        // The token path (/api/v1/*) for other systems: a bearer token and
        // nothing else. No cookie, session or CSRF middleware: with
        // sanctum.guard = [] the session is never consulted, and none is
        // started, so the path sets no cookie either.
        //
        // No CSRF check, on purpose: a browser never sends an Authorization
        // header by itself, and a foreign page cannot set one without a CORS
        // preflight that fails. A "safety" CSRF check would tie this path to
        // browser state and lock the arr apps out (ADR-0007 point 5).
        //
        // LimitRequestBody runs before it as global middleware (appended
        // above), so an oversized body is refused before the token is looked up.
        //
        // Two rate limits: per source address before the token is looked up
        // (LimitTokenPathByAddress), so a flood of made-up bearers is cut off
        // early; and per token after the sign-in (AppServiceProvider::
        // limitTheTokenApi). Laravel sorts `throttle:` behind `auth:` anyway,
        // so only a token that signed in counts against its own budget.
        $middleware->group('token-api', [
            LimitTokenPathByAddress::class,
            // Only /api/v1/satellite/*: 10 failed token checks from one address, 5 minutes locked (task 18).
            LimitSatelliteAuthFailures::class,
            'auth:sanctum',
            'throttle:'.AppServiceProvider::TOKEN_API_TOKEN_LIMITER,
            SubstituteBindings::class,
        ]);

        // The first refuses another site's request without a session before anything sets a cookie.
        // Ahead of the sign-in check, which answers a visitor without a session before the rest of the group runs.
        $middleware->web(prepend: [RefuseForeignRequestWithoutSession::class, ForgetPlainRememberCookie::class]);

        $middleware->web(append: [
            // Before anything reads the account: a locked one is signed out.
            SignOutLockedAccount::class,
            // A sign-in method the operator switched off answers 403 (task 11).
            EnsureLoginMethodEnabled::class,
            // An account that needs a second factor and has none in this
            // session is sent to set one up or to prove it (task 12).
            EnsureMfaSatisfied::class,
            // Nor does it remove its last one itself (task 12).
            KeepRequiredSecondFactor::class,
            // The security changes of Fortify's routes need a fresh second
            // factor (task 11); our routes name it with `confirmed:<action>`.
            RequireConfirmation::class,
            HandleAppearance::class,
            // A page of the setup steps sends the save that works back to the wizard (task 22a).
            ReturnToSetup::class,
            // After the session (the user's profile), before the page props.
            SetLocale::class,
            // Every route with `{user}` (ADR-0038).
            HideUnseenAccounts::class,
            HandleInertiaRequests::class,
            // No `AddLinkHeadersForPreloadedAssets` here: it printed one `Link` entry per script, style and font,
            // each with the nonce of the answer, about 4 KiB. With the policy and the cookies that is more than
            // the 4 KiB header buffer of a default nginx in front, which answers 502 "upstream sent too big
            // header" (ADR-0023). The page names the same files in its own <link rel="modulepreload"> tags.
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // First, and it renders nothing itself: an answer made before SetLocale ran gets its language from the request.
        $exceptions->render(function (Throwable $e, Request $request): null {
            SetLocale::chooseForRefusal($request);

            return null;
        });

        // A failed validation goes back with its messages and without the input. The framework would flash every field
        // into the session, also of a visitor without a sign-in; no page reads it back (Inertia forms keep what was
        // typed in the browser). A response of the request's own and JSON answers are the framework's.
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($e->response !== null || $request->is('api/*') || $request->expectsJson()) {
                return null;
            }

            return redirect($e->redirectTo ?? url()->previous())->withErrors($e->errors(), $e->errorBag);
        });

        // A passkey the WebAuthn library rejects (wrong origin, bad signature,
        // a challenge of another ceremony) is a refused request, not an error
        // of the server; laravel/passkeys lets some of these through unhandled.
        $exceptions->render(fn (WebauthnException $e, Request $request) => $request->expectsJson()
            ? response()->json(['message' => __('passkeys.invalid'), 'errors' => ['credential' => [__('passkeys.invalid')]]], 422)
            : back()->withErrors(['credential' => __('passkeys.invalid')]));

        // A wait for a row or a lock that ran out (lock_timeout, SQLSTATE 55P03): the transaction is rolled back and
        // nothing is stored. One place for every writing route: a message instead of an error page. A form of the pages
        // keeps what was typed, because it comes back with an error (ADR-0035).
        $exceptions->render(function (QueryException $e, Request $request) {
            if ((string) $e->getCode() !== '55P03') {
                return null;
            }
            $message = __('request.busy');
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['error' => 'busy', 'message' => $message], 503, ['Retry-After' => '5']);
            }
            Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

            return back(303)->withErrors(['busy' => $message]);
        });

        // A statement ran into the time limit of a web request (ADR-0045, SQLSTATE 57014). A page that was only read
        // answers with a page of its own: going back could lead to itself.
        $exceptions->render(function (QueryException $e, Request $request) {
            if ((string) $e->getCode() !== '57014') {
                return null;
            }
            $message = __('request.too_slow');
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['error' => 'too_slow', 'message' => $message], 503, ['Retry-After' => '30']);
            }
            if ($request->isMethodSafe()) {
                return response()->view('errors.too-slow', [], 503, ['Retry-After' => '30']);
            }
            Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

            return back(303)->withErrors(['busy' => $message]);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
