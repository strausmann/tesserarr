<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\LoginMethodGuard;
use App\Models\User;
use App\Runtime\E2eImage;
use App\Runtime\InstanceRole;
use App\Runtime\RoleBoot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

// The browser tests sign in through /_testing/login/{role}. The route exists
// only in the e2e image: its stage adds routes/testing.php and app/Testing/
// and creates the marker file. These tests build that layout in a temporary
// directory and point E2eImage at it, so they never touch the checkout: a
// marker left behind there would offer the sign-in to a local server.

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/tesserarr-e2e-image-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->root.'/routes');
    File::copy(base_path(E2eImage::ROUTES), $this->root.'/'.E2eImage::ROUTES);
    E2eImage::useRoot($this->root);
});

afterEach(function () {
    E2eImage::useRoot(null);
    File::deleteDirectory($this->root);
});

/** Creates the marker and registers the routes as the e2e image would at boot. */
function bootE2eImage(string $root): void
{
    touch($root.'/'.E2eImage::MARKER);
    E2eImage::registerRoutes();
    Route::getRoutes()->refreshNameLookups();
}

it('does not register /_testing/login without the marker of the e2e image', function () {
    E2eImage::registerRoutes();

    expect(Route::has('testing.login'))->toBeFalse();
    $this->get('/_testing/login/operator')->assertNotFound();
    $this->assertGuest();
    expect(User::query()->count())->toBe(0);
});

it('does not register /_testing/login when the route file is missing', function () {
    touch($this->root.'/'.E2eImage::MARKER);
    unlink($this->root.'/'.E2eImage::ROUTES);

    expect(E2eImage::enabled())->toBeFalse();
    E2eImage::registerRoutes();
    expect(Route::has('testing.login'))->toBeFalse();
});

it('signs in the fixture account of the role with that role and redirects to its home', function (string $role, string $roleName, string $home) {
    bootE2eImage($this->root);

    $this->get("/_testing/login/{$role}")->assertRedirect(route($home));

    $user = User::query()->sole();
    expect($user->username)->toBe("e2e-{$role}")
        ->and($user->getRoleNames()->all())->toBe([$roleName]);
    $this->assertAuthenticatedAs($user);
})->with([
    'friend' => ['friend', 'user', 'friend.home'],
    'operator' => ['operator', 'operator', 'dashboard'],
    'colleague' => ['colleague', 'user', 'friend.home'],
    'leaver' => ['leaver', 'user', 'friend.home'],
]);

// The whole route set as the image boots it: the bound on numeric ids (RoleBoot) must leave the name in
// /_testing/login/{role} alone, although `role` is an id everywhere else.
it('still reaches the sign-in by role name after the routes of an instance are set up', function () {
    touch($this->root.'/'.E2eImage::MARKER);
    RoleBoot::routes(InstanceRole::Central);
    Route::getRoutes()->refreshNameLookups();

    $this->get('/_testing/login/operator')->assertRedirect(route('dashboard'));
});

// The colleague is the account the keyboard cases open dialogs of that need something to show: the second factors
// an operator may reset, the passkey that is renamed, the way in that is let go.
it('gives the colleague an authenticator app, one passkey and one connected way, once', function () {
    bootE2eImage($this->root);

    $this->get('/_testing/login/colleague');
    $this->get('/_testing/login/colleague');

    $user = User::query()->sole();
    expect($user->username)->toBe('e2e-colleague')
        ->and($user->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->passkeys()->count())->toBe(1)
        ->and($user->passkeys()->sole()->name)->toBe('E2E Key')
        ->and($user->identities()->count())->toBe(1)
        ->and($user->identities()->sole()->method)->toBe('plex');
});

it('gives the sole account one passkey as its only way to sign in, once', function () {
    bootE2eImage($this->root);

    $this->get('/_testing/login/sole');
    $this->get('/_testing/login/sole');

    $user = User::query()->sole();
    expect($user->passkeys()->count())->toBe(1)
        ->and($user->identities()->count())->toBe(0)
        ->and($user->pgp_public_key)->not->toBeNull()
        ->and(app(LoginMethodGuard::class)->methods($user))->toBe(1);
});

it('leaves the friend without any second factor, passkey or connected way', function () {
    bootE2eImage($this->root);

    $this->get('/_testing/login/friend');

    $user = User::query()->sole();
    expect($user->two_factor_confirmed_at)->toBeNull()
        ->and($user->passkeys()->count())->toBe(0)
        ->and($user->identities()->count())->toBe(0);
});

it('answers 404 on /_testing/login for an unknown role', function () {
    bootE2eImage($this->root);

    $this->get('/_testing/login/root')->assertNotFound();
    $this->assertGuest();
});

it('answers 404 when the marker disappears after the route was registered', function () {
    bootE2eImage($this->root);
    unlink($this->root.'/'.E2eImage::MARKER);

    $this->get('/_testing/login/operator')->assertNotFound();
    $this->assertGuest();
    expect(User::query()->count())->toBe(0);
});

it('reuses the fixture account on a second sign-in', function () {
    bootE2eImage($this->root);

    $this->get('/_testing/login/friend');
    $this->get('/_testing/login/friend');

    expect(User::query()->count())->toBe(1);
});

// Parallel workers of the browser tests sign in as the same account at the same moment: taking the role away and
// giving it again collided on model_has_roles_pkey (a 500 on /_testing/login).
it('leaves the role rows alone when the account already has its role, and repairs them otherwise', function () {
    bootE2eImage($this->root);
    $this->get('/_testing/login/operator');

    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (str_contains($query->sql, 'model_has_roles') && ! str_starts_with($query->sql, 'select')) {
            $writes[] = $query->sql;
        }
    });
    $this->get('/_testing/login/operator');
    expect($writes)->toBe([]);

    User::query()->sole()->syncRoles(['user']);
    $this->get('/_testing/login/operator');
    expect(User::query()->sole()->getRoleNames()->all())->toBe(['operator']);
});

// Two first sign-ins at once both find the account without its role: the second waits for the first.
it('locks the account row before it looks at the role', function () {
    bootE2eImage($this->root);

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });
    $this->get('/_testing/login/operator');

    $lock = array_key_first(array_filter($queries, fn (string $sql) => str_contains($sql, 'for update')));
    $write = array_key_first(array_filter($queries, fn (string $sql) => str_starts_with($sql, 'insert into "model_has_roles"')));
    expect($lock)->not->toBeNull()->and($write)->not->toBeNull()->and($lock)->toBeLessThan($write);
});

it('starts each sign-in with an empty throttle counter,so what an earlier spec used up cannot refuse the next', function () {
    bootE2eImage($this->root);
    Route::middleware('web')->get('/_probe/throttled', fn () => 'ok')->middleware('throttle:2,1,probe');

    $this->get('/_testing/login/operator');
    $this->get('/_probe/throttled')->assertOk();
    $this->get('/_probe/throttled')->assertOk();
    $this->get('/_probe/throttled')->assertStatus(429);

    // The next spec signs in as the same account: its counter is empty again.
    $this->get('/_testing/login/operator');
    $this->get('/_probe/throttled')->assertOk();
});

it('looks up the marker in the application root again once the override is cleared', function () {
    touch($this->root.'/'.E2eImage::MARKER);
    expect(E2eImage::enabled())->toBeTrue();

    E2eImage::useRoot(null);

    expect(E2eImage::enabled())->toBe(is_file(base_path(E2eImage::MARKER)));
});

// Last in the file: none of the tests above may leave a marker in the checkout
// or change its route file.
it('leaves no marker in the checkout and its route file in place', function () {
    expect(base_path(E2eImage::MARKER))->not->toBeFile()
        ->and(base_path(E2eImage::ROUTES))->toBeFile()
        ->and(base_path(E2eImage::ROUTES.'.away'))->not->toBeFile();
});
