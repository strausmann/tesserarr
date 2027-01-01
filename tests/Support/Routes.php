<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Helpers for the tests that count routes against the Authorizer
| (tests/Feature/Security/AuthorizerCallersTest.php) and for tokens in tests.
| Loaded by tests/Pest.php.
*/

namespace Tests\Support;

use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Catalog\Attributes\CatalogAccess;
use App\Catalog\BulkGrantAction;
use App\Catalog\FolderSearch;
use App\Catalog\GrantGate;
use App\Catalog\GrantRules;
use App\Catalog\LevelBrowser;
use App\Http\Controllers\Concerns\RespondsWithLevels;
use App\Http\SelfService;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Spatie\Permission\Models\Role;

/**
 * Routes anybody may call without signing in. A fixed list: a new route that
 * is neither here, nor self-service, nor behind the Authorizer fails the
 * caller test.
 */
const PUBLIC_ROUTES = [
    'up',
    'login',
    'passkeys/login*',
    'auth/*',
    // The link of an invitation (task 10): the token is the proof; the
    // redemption with a password or a passkey (task 11): the reservation is.
    'invite',
    'invite/*',
    // The first run (task 11): the one-time setup code is the proof; 404 once an operator exists.
    'setup',
    'two-factor-challenge',
    // The running version, without a session (task 7a, RoleBoot::routes).
    'api/v1/app/version',
    // Where a password manager finds the passkey pages (well-known URI).
    '.well-known/passkey-endpoints',
    // The link of the address confirmation mail; the token is the proof (task 8a, K9).
    'email/confirm',
];

/**
 * Self-service routes of the framework packages, whose controllers cannot
 * carry the #[SelfService] attribute: they need a signed-in user, no
 * permission (pre-flight K9: /logout, /user/*, /confirm-password).
 */
const VENDOR_SELF_SERVICE_ROUTES = [
    'logout',
    'user/*',
    // The redirect to the own profile (Route::redirect, no controller of ours).
    'settings',
    // Channel authorisation: the route needs a session, and the one channel
    // (routes/channels.php) is the account's own. A channel that needs a
    // permission asks the Authorizer.
    'broadcasting/auth',
];

/**
 * Routes outside the three auth groups (web, session-api, token-api), each
 * with its reason. Everything else belongs to exactly one group
 * (tests/Feature/Security/RouteInventoryTest.php).
 */
const UNGROUPED_ROUTES = [
    // The health check of the framework, for both roles; no session, no token.
    'up',
    // The running version, without a session on purpose (task 7a,
    // RoleBoot::routes): the checks of an unattended tab must not keep its
    // sign-in alive. It sends no cookie and reads none.
    'api/v1/app/version',
    // The logo of an OIDC provider (operator ruling 08.12.2026, rereview N1):
    // public and cached for a year, so it sends no cookie and reads none.
    'auth/oidc/logos/{hash}',
];

/**
 * Routes that change something but write no audit entry, keyed by URI
 * pattern, each with its reason. Every other mutating route carries
 * `->defaults('audited', true)` and writes an entry (Spec 12.10).
 */
const UNAUDITED_MUTATIONS = [
    // Signing in and out (Spec 12.10: "except the sign-in"); task 11 logs sign-ins.
    'login' => 'sign-in',
    'logout' => 'sign-out',
    'two-factor-challenge' => 'sign-in',
    'passkeys/login' => 'sign-in',
    // Starts an OIDC sign-in (task 13): a flow in the own session, nothing
    // else; an auto-link of the callback is logged as identity.auto_linked.
    'auth/oidc/*/start' => 'sign-in',
    // Starts a Plex sign-in (task 14): a PIN in the own session, nothing else.
    'auth/plex/start' => 'sign-in',
    // Hands the token of an invitation over for the next header sign-in (task
    // 15): a value in the own session for ten minutes, nothing else.
    'auth/header/invitation' => 'sign-in',
    // The confirmed change to the account the portal names: a sign-in like the entry.
    'auth/header/switch' => 'sign-in',
    // Starts linking one more sign-in method (task 16): a link intent and a flow in the own
    // session, nothing else; the link itself is logged as identity.linked by its callback.
    'account/identities/link' => 'starts a link flow in the own session',
    // Proving who one is before a sensitive action changes nothing.
    // A fresh second factor for one security change (task 11): proves who one
    // is, changes nothing; the change it allows is logged by its own route.
    'confirmation/*/passkey' => 'confirmation of the own identity',
    'confirmation/*/totp' => 'confirmation of the own identity',
    'confirmation/*/password' => 'confirmation of the own identity',
    'confirmation/*/upstream' => 'confirmation of the own identity',
    'user/confirm-password' => 'confirmation of the own identity',
    // Answers whether a channel may be joined; no change.
    'broadcasting/auth' => 'channel authorisation',
    // Checks the rows of a selection while a path is typed (task 22b): it reads the file system and the shares, and writes nothing.
    'api/v1/app/media-shares/plex/*/check' => 'reads only, writes nothing',
    // Asks the mail server once whether a device sign-in was confirmed; the
    // sign-in it completes (or fails) is logged as mail.connect (task 10a).
    'settings/mail/device/poll' => 'poll of a sign-in in progress',
    // Route::redirect answers every method with a redirect.
    'settings' => 'redirect',
    // Shows who invites and until when; nothing is used up. The redemption
    // itself is logged by the sign-in method that does it (task 10, K18).
    'invite' => 'reads an invitation',
    // Hold an invitation (or the setup code) for one session for ten minutes
    // (task 11); a refusal is logged, the redemption when it completes.
    'invite/reserve' => 'reservation of a redemption in progress',
    'setup' => 'reservation of the first run in progress',
    // Preferences of the own interface, not an administrative action.
    'settings/language' => 'own preference',
    'api/v1/app/me/ui/collapsed' => 'own preference',
    // The second factor of a signed-in session (task 12): proves who one is,
    // like the challenge of the sign-in; a recovery code used here is logged.
    'mfa/challenge/totp' => 'second factor of the sign-in',
    'mfa/challenge/passkey' => 'second factor of the sign-in',
    // Asks plex.tv for a PIN and keeps it in the session (task 19); nothing is stored. The sign-in that
    // completes it is logged as connection.plex_link.
    'api/v1/app/connections/*/plex/pin' => 'asks plex.tv for a PIN; the sign-in it starts is logged when it completes',
    // The satellite's two calls that run all day (task 18): a heartbeat updates
    // last_seen_at, a claim hands out a job. Logging each would bury the log
    // under one entry every 5 s; what matters is logged: registration,
    // revocation, the probe, every finished job and every address lock.
    'api/v1/satellite/heartbeat' => 'presence signal of a satellite, every 30 s',
    'api/v1/satellite/jobs/claim' => 'polling of a satellite, every 5 s; the job it ends is logged',
    // The folders of a scan (task 18a): dozens of batches per scan; the job they belong to is logged when it ends.
    'api/v1/satellite/jobs/*/index-batch' => 'bulk data of a scan in progress; the job it belongs to is logged when it ends',
];

/**
 * Routes that write something (a mutating method, or the GET callback that
 * stores a sign-in) without reading the actor's account under its row first
 * (App\Mfa\LiveSession), keyed by route name, each with its reason. Every other
 * such route is called by tests/Feature/Security/RouteInventoryTest.php with a
 * lock or recovery that lands while the request runs, and must change nothing.
 */
const ACTOR_CHECK_EXEMPT = [
    // Nobody is signed in: the password, passkey, link or code of the request is the proof.
    'login.store' => 'sign-in: no actor yet',
    'passkey.login' => 'sign-in: no actor yet',
    'two-factor.login.store' => 'sign-in: no actor yet',
    'oidc.start' => 'sign-in: no actor yet',
    'plex.start' => 'sign-in: no actor yet',
    'header.invitation' => 'sign-in: no actor yet',
    'header.switch' => 'sign-in: ends the first session and signs in the account the portal names, writes nothing of the first',
    'invite.check' => 'reads the invitation',
    'invite.reserve' => 'the invitation link is the proof',
    'invite.password' => 'the invitation link is the proof; no account is signed in',
    'invite.passkey' => 'the invitation link is the proof; no account is signed in',
    'email.confirm' => 'the link of the confirmation mail is the proof',
    'setup.store' => 'the setup code is the proof; no account exists yet',
    // Writes to the own session only, or ends it.
    'logout' => 'ends the own session',
    'confirmation.passkey' => 'proves the identity; writes the own session and the use counter of the passkey',
    'confirmation.totp' => 'proves the identity; writes the own session only',
    'confirmation.password' => 'proves the identity; writes the own session only',
    'confirmation.upstream' => 'proves the identity; writes the own session, an audit entry and a mail to the account',
    'password.confirm.store' => 'answers 404',
    'mfa.challenge.totp' => 'second factor of the own session',
    'mfa.challenge.passkey' => 'second factor of the own session; writes the use counter of the passkey',
    'account.identities.link' => 'starts a flow in the own session; the link itself is checked (IdentityLinker)',
    'app-api.connections.plex.pin' => 'keeps a PIN in the own session; storing the token is checked',
    // Changes no access, account or setting.
    'broadcasting/auth' => 'channel authorisation, writes nothing',
    'settings' => 'redirect',
    'app-api.media-shares.plex.check' => 'reads only',
    'settings.mail.test' => 'sends a test mail to the actor\'s own confirmed address; changes no setting',
    'app-api.connections.test' => 'stores the outcome of a probe of what is stored (for Plex also the server identifier); a job for a satellite is queued under the row (SatelliteJobs::enqueue)',
    'app-api.connections.test_draft' => 'writes the audit entry of a probe; a job for a satellite is queued under the row (SatelliteJobs::enqueue, ConnectionDraftSignInTest)',
    'app-api.connections.test_all' => 'queues probes of what is stored; the run ends with a lock or recovery of who started it (TestNextConnection)',
    'app-api.shares.rescan' => 'queues a new reading of the folder index',
    'language.update' => 'own display preference',
    'app-api.me.ui.collapsed' => 'own display preference',
    'api.satellite.heartbeat' => 'presence signal of a satellite',
    // Callbacks on GET that link a sign-in method to a signed-in account.
    'oidc.callback' => 'linking checks the sign-in under the account row (IdentityLinker::link, LiveSessionUseTest)',
    'plex.callback' => 'linking checks the sign-in under the account row (IdentityLinker::link, LiveSessionUseTest)',
    'header.enter' => 'linking checks the sign-in under the account row (IdentityLinker::link, LiveSessionUseTest)',
];

/**
 * Routes that write on GET: they are checked like the mutating ones, or listed
 * above with a reason. Any request of a signed-in account may also clear
 * `requires_own_factor` (EnsureMfaSatisfied), under the account row too.
 */
const WRITING_GET_ROUTES = ['settings.mail.callback', 'app-api.connections.folders', 'oidc.callback', 'plex.callback', 'header.enter'];

/**
 * The routes that take a body of another size than the 64 KiB of the rest of
 * the API (limit.body:<bytes>), each with its limit and its reason. A route
 * that raises its limit is added here on purpose or the inventory fails
 * (tests/Feature/Security/RouteInventoryTest.php, pre-flight K3, P10).
 */
const BODY_LIMIT_EXCEPTIONS = [
    // Keep sorted by name: the inventory compares the list in that order.
    // The result of a job may weigh 256 KiB (SubmitResultController::MAX_RESULT_BYTES) plus its frame.
    'api.satellite.jobs.result' => 270_000,
    // 500 folder entries (task 18a); at most about 800 KB, the satellite closes a batch before that.
    'api.satellite.jobs.index_batch' => 1_048_576,
    // An armored public PGP key of up to 64 KiB, escaped in JSON (RecipientKey::BODY_LIMIT): the account's own key and
    // the key an invitation carries.
    'account.pgp-key' => 81_920,
    'app-api.invitations.store' => 81_920,
    'api.invitations.store' => 81_920,
    // Up to 500 paths of 2 KiB each in one bulk grant action (task 21).
    'app-api.shares.grants.bulk' => 1_150_000,
    // The check of up to 100 rows of the import from Plex while a path is typed (task 22b): two paths of 4096 bytes each at most.
    'app-api.media-shares.plex.check' => 1_048_576,
    // The creation of up to 50 rows with two paths of 4096 bytes each (task 22b): 512 KiB.
    'app-api.media-shares.plex.store' => 524_288,
    // The logo of an OIDC provider is uploaded as multipart (operator ruling 08.12.2026).
    'settings.oidc.logo.store' => 278_528,
];

/** @return list<string> the auth groups (web, session-api, token-api) of $route */
function authGroupsOf(Route $route): array
{
    return array_values(array_intersect(['web', 'session-api', 'token-api'], $route->gatherMiddleware()));
}

/** Changes something: POST, PUT, PATCH or DELETE. */
function isMutating(Route $route): bool
{
    return array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) !== [];
}

/** Why $route writes no audit entry, or null when it must write one. */
function unauditedReason(Route $route): ?string
{
    foreach (UNAUDITED_MUTATIONS as $pattern => $reason) {
        if (fnmatch($pattern, $route->uri())) {
            return $reason;
        }
    }

    return null;
}

/** An API token of $owner (an operator by default) that carries $abilities. */
function tokenWith(array $abilities, ?User $owner = null): PersonalAccessToken
{
    $owner ??= User::factory()->operator()->create();

    return $owner->createToken('test', $abilities)->accessToken;
}

/** @return list<Route> every route except the public ones and the self-service ones */
function protectedRoutes(): array
{
    return array_values(array_filter(
        RouteFacade::getRoutes()->getRoutes(),
        fn (Route $route) => ! isPublicRoute($route) && ! isSelfServiceRoute($route),
    ));
}

function isPublicRoute(Route $route): bool
{
    return matchesAny($route, PUBLIC_ROUTES);
}

function isSelfServiceRoute(Route $route): bool
{
    if (matchesAny($route, VENDOR_SELF_SERVICE_ROUTES)) {
        return true;
    }

    $controller = $route->getAction('controller');
    if (! is_string($controller)) {
        return false;
    }

    [$class, $method] = str_contains($controller, '@') ? explode('@', $controller, 2) : [$controller, '__invoke'];
    if (! class_exists($class)) {
        return false;
    }

    if ((new ReflectionClass($class))->getAttributes(SelfService::class) !== []) {
        return true;
    }

    return method_exists($class, $method) && (new ReflectionMethod($class, $method))->getAttributes(SelfService::class) !== [];
}

/** @param list<string> $patterns */
function matchesAny(Route $route, array $patterns): bool
{
    foreach ($patterns as $pattern) {
        if (fnmatch($pattern, $route->uri())) {
            return true;
        }
    }

    return false;
}

/**
 * Calls $route as the user with the least privilege there is: signed in,
 * not locked, without any role. Route parameters get the id of an existing
 * row where the binding needs one, otherwise a placeholder.
 */
function callWithLeastPrivilege(Route $route): TestResponse
{
    $nobody = User::factory()->create(['username' => 'nobody-'.bin2hex(random_bytes(6))]);
    $method = collect($route->methods())->first(fn (string $m) => $m !== 'HEAD') ?? 'GET';

    $uri = preg_replace_callback('/\{(\w+)\??\}/', fn (array $m) => match ($m[1]) {
        'role' => (string) Role::findByName(Roles::USER, 'web')->id,
        'token' => (string) $nobody->createToken('route parameter', ['catalog.browse'])->accessToken->getKey(),
        default => (string) $nobody->id,
    }, $route->uri());

    $uri = '/'.ltrim((string) $uri, '/');

    // The token path signs in with a bearer token only: a token of the same
    // account that carries every permission, so the owner's missing
    // permission is what refuses.
    if (in_array('token-api', $route->gatherMiddleware(), true)) {
        $plain = $nobody->createToken('least privilege', Permission::values(Permission::cases()))->plainTextToken;

        return test()->withToken($plain)->json($method, $uri);
    }

    $request = test()->actingAs($nobody, 'web');
    // The session path needs the app's header (RequireAppHeader), or it
    // refuses before the permission is asked.
    if (in_array('session-api', $route->gatherMiddleware(), true)) {
        $request = $request->withHeader('X-Requested-With', 'tesserarr');
    }

    return $request->json($method, $uri);
}

/**
 * The classes that decide or show what a media share holds (task 21). A
 * controller that takes one of them reaches folders; its action must say so
 * with #[CatalogAccess], and the gate is entered exactly once per request.
 */
const CATALOG_CLASSES = [
    BulkGrantAction::class,
    FolderSearch::class,
    GrantGate::class,
    GrantRules::class,
    LevelBrowser::class,
];

/** @return array{string, string}|null controller class and method of $route */
function controllerOf(Route $route): ?array
{
    $controller = $route->getAction('controller');
    if (! is_string($controller)) {
        return null;
    }
    [$class, $method] = str_contains($controller, '@') ? explode('@', $controller, 2) : [$controller, '__invoke'];

    return class_exists($class) && method_exists($class, $method) ? [$class, $method] : null;
}

/** @return list<Route> the routes whose action carries #[CatalogAccess] */
function catalogRoutes(): array
{
    return array_values(array_filter(
        RouteFacade::getRoutes()->getRoutes(),
        function (Route $route): bool {
            $target = controllerOf($route);

            return $target !== null && (new ReflectionMethod($target[0], $target[1]))->getAttributes(CatalogAccess::class) !== [];
        },
    ));
}

/**
 * The routes whose controller reaches one of $classes: through its
 * constructor, through the parameters of the action, or through the trait
 * that builds a level response.
 *
 * @param  list<class-string>  $classes
 * @return list<Route>
 */
function routesTouching(array $classes): array
{
    return array_values(array_filter(
        RouteFacade::getRoutes()->getRoutes(),
        function (Route $route) use ($classes): bool {
            $target = controllerOf($route);
            if ($target === null) {
                return false;
            }
            $reflection = new ReflectionClass($target[0]);
            $parameters = array_merge($reflection->getConstructor()?->getParameters() ?? [], $reflection->getMethod($target[1])->getParameters());
            foreach ($parameters as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof ReflectionNamedType && in_array($type->getName(), $classes, true)) {
                    return true;
                }
            }

            return in_array(RespondsWithLevels::class, class_uses($target[0]) ?: [], true);
        },
    ));
}
