<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Runtime;

use App\Http\Controllers\HealthController;
use App\Http\Controllers\Ui\VersionController;
use App\Http\Middleware\AddLiveStamp;
use App\Http\Middleware\NameLiveConnection;
use App\Identity\Oidc\OidcLogoController;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Fortify;

/**
 * Applies the instance role before any other provider boots.
 *
 * A satellite overrides cache, session and queue itself instead of trusting
 * the environment: a forgotten CACHE_STORE=database must not make it look
 * for a database it does not have.
 */
final class RoleBoot
{
    /** Route parameters that hold the id of a row. */
    private const NUMERIC_PARAMETERS = ['grant', 'identity', 'invitation', 'job', 'passkey', 'pin', 'prefix', 'provider', 'role', 'satellite', 'share', 'token', 'user'];

    private const NUMERIC_ID = '[0-9]{1,18}';

    public static function apply(Application $app, InstanceRole $role): void
    {
        $app->instance(InstanceRole::class, $role);

        // Static flag: reset it for the central role as well, so one booted
        // satellite does not hide the login routes of the next application
        // in the same process (tests).
        Fortify::$registersRoutes = $role === InstanceRole::Central;

        if ($role === InstanceRole::Satellite) {
            self::satellite($app);
        }
    }

    /**
     * Routes and broadcast channels per role. The health route /up is ours
     * (HealthController) for both roles; a satellite has no other web route.
     */
    public static function routes(InstanceRole $role): void
    {
        Route::get('up', HealthController::class);

        if ($role !== InstanceRole::Central) {
            return;
        }

        $routes = dirname(__DIR__, 2).'/routes';

        // Fortify's routes, ours to list (task 12: no recovery code routes of Fortify).
        Route::middleware('web')->group($routes.'/fortify.php');
        Route::middleware('web')->group($routes.'/web.php');
        // The sign-in of the browser tests, in the e2e image only.
        E2eImage::registerRoutes();
        // The running version, asked by an open tab every five minutes
        // (lib/updates.svelte.ts). Outside the `web` group on purpose: no
        // session is read or written, so the checks of an unattended tab
        // never keep its sign-in alive past SESSION_LIFETIME, and no session
        // row is created for them. The version is no secret: every answer
        // names it in X-Tesserarr-Version.
        Route::get('api/v1/app/version', VersionController::class)->name('app-api.version');
        // The logo of an OIDC provider (operator ruling 08.12.2026), shown on
        // the sign-in page and cached publicly for a year: outside the `web`
        // group, so the answer carries no session or XSRF cookie a shared
        // cache could hand to the next visitor (rereview N1). Addressed by the
        // SHA-256 of the image (OidcProviderLogos).
        Route::get('auth/oidc/logos/{hash}', OidcLogoController::class)->where('hash', '[0-9a-f]{64}')->name('oidc.logo');
        // The app API (session) before the token API, so /api/v1/app/* never
        // falls into a token route.
        Route::middleware('session-api')->prefix('api/v1/app')->name('app-api.')->group($routes.'/api_app.php');
        Route::middleware('token-api')->prefix('api/v1')->name('api.')->group($routes.'/api.php');

        // Limited: a page subscribes to a handful of channels, a guest to none.
        Broadcast::routes(['middleware' => ['web', 'throttle:120,1,broadcasting/auth', AddLiveStamp::class, NameLiveConnection::class]]);
        require $routes.'/channels.php';

        self::boundNumericIds();
    }

    /**
     * Every id of a row is a 64 bit number. A parameter that takes one is
     * bounded to 18 digits for every route here, so a longer number or a word
     * is a route that does not exist (404) instead of an error of PHP or of
     * the database. A parameter with a constraint of its own keeps it (the
     * slug of `auth/oidc/{provider}`). A new id parameter goes into this list;
     * tests/Feature/Security/RouteInputTest.php fails until it does.
     */
    private static function boundNumericIds(): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach (array_intersect($route->parameterNames(), self::NUMERIC_PARAMETERS) as $name) {
                if (in_array($route->wheres[$name] ?? null, [null, '[0-9]+'], true)) {
                    $route->where($name, self::NUMERIC_ID);
                }
            }
        }
    }

    private static function satellite(Application $app): void
    {
        $config = $app->make('config');

        // @phpstan-ignore disallowed.method (the role is fixed for the process: this runs once while the providers register, before the first request)
        $config->set([
            'cache.default' => 'array',
            'session.driver' => 'array',
            'queue.default' => 'sync',
            // The local disk would otherwise register a /storage/{path} route.
            'filesystems.disks.local.serve' => false,
        ]);

        $db = $app->make(DatabaseManager::class);

        foreach (array_keys($config->get('database.connections', [])) as $name) {
            $db->extend((string) $name, static fn () => throw new SatelliteHasNoDatabase((string) $name));
        }
    }
}
