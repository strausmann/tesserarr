<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\Identity;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Models\User;
use App\Runtime\E2eImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// The browser tests get their invitations from /_testing/invitation/{kind}
// (the header portal spec redeems one). Like the sign-in route it exists only
// in the e2e image; these tests build that layout in a temporary directory, as
// E2eLoginTest does, and never touch the checkout.

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/tesserarr-e2e-invitation-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->root.'/routes');
    File::copy(base_path(E2eImage::ROUTES), $this->root.'/'.E2eImage::ROUTES);
    E2eImage::useRoot($this->root);
});

afterEach(function () {
    E2eImage::useRoot(null);
    File::deleteDirectory($this->root);
});

/** Creates the marker and registers the routes as the e2e image would at boot. */
function bootE2eInvitationImage(string $root): void
{
    touch($root.'/'.E2eImage::MARKER);
    E2eImage::registerRoutes();
    Route::getRoutes()->refreshNameLookups();
}

/** The token of a link `/invite#<token>` as the route answers it. */
function tokenOfAnswer(TestResponse $response): string
{
    $path = (string) $response->json('path');
    expect($path)->toStartWith('/invite#');

    return substr($path, strlen('/invite#'));
}

it('does not register /_testing/invitation without the marker of the e2e image', function () {
    E2eImage::registerRoutes();

    expect(Route::has('testing.invitation'))->toBeFalse();
    $this->get('/_testing/invitation/access')->assertNotFound();
    expect(Invitation::query()->count())->toBe(0);
});

it('answers 404 when the marker disappears after the route was registered', function () {
    bootE2eInvitationImage($this->root);
    unlink($this->root.'/'.E2eImage::MARKER);

    $this->get('/_testing/invitation/access')->assertNotFound();
    expect(Invitation::query()->count())->toBe(0);
});

it('answers 404 for an unknown kind and issues nothing', function () {
    bootE2eInvitationImage($this->root);

    $this->get('/_testing/invitation/setup')->assertNotFound();
    expect(Invitation::query()->count())->toBe(0);
});

it('issues an open access invitation and answers with its link, the token in the fragment only', function () {
    bootE2eInvitationImage($this->root);

    $response = $this->get('/_testing/invitation/access')->assertCreated();

    $token = tokenOfAnswer($response);
    $invitation = app(InvitationService::class)->find($token);
    expect($invitation)->toBeInstanceOf(Invitation::class)
        ->and($invitation->kind)->toBe(InvitationKind::Access)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('issues an invitation that has run out: the link is answered, redeeming it is not possible', function () {
    bootE2eInvitationImage($this->root);

    $response = $this->get('/_testing/invitation/expired')->assertCreated();

    $token = tokenOfAnswer($response);
    expect(app(InvitationService::class)->find($token))->toBeNull()
        ->and(Invitation::query()->sole()->expires_at->isPast())->toBeTrue();
});

it('issues a recovery invitation for the fixture account of the role user', function () {
    bootE2eInvitationImage($this->root);

    $response = $this->get('/_testing/invitation/recovery')->assertCreated();

    $invitation = app(InvitationService::class)->find(tokenOfAnswer($response));
    $account = User::query()->where('username', 'e2e-friend')->sole();
    expect($invitation)->toBeInstanceOf(Invitation::class)
        ->and($invitation->kind)->toBe(InvitationKind::Recovery)
        ->and((int) $invitation->for_user_id)->toBe((int) $account->getKey())
        ->and($account->getRoleNames()->all())->toBe(['user']);
});

it('uses the fixture account again for a second recovery invitation', function () {
    bootE2eInvitationImage($this->root);

    $this->get('/_testing/invitation/recovery')->assertCreated();
    $this->get('/_testing/invitation/recovery')->assertCreated();

    expect(User::query()->where('username', 'e2e-friend')->count())->toBe(1)
        ->and(Invitation::query()->count())->toBe(2);
});

it('removes the accounts of the portal specs and leaves every other account', function () {
    bootE2eInvitationImage($this->root);
    $portal = User::factory()->create();
    Identity::query()->create(['user_id' => $portal->getKey(), 'method' => 'header', 'provider_key' => '', 'subject' => 'e2e-0123456789']);
    $other = User::factory()->create();
    Identity::query()->create(['user_id' => $other->getKey(), 'method' => 'header', 'provider_key' => '', 'subject' => 'somebody']);
    $plain = User::factory()->create();

    $this->getJson('/_testing/portal-accounts/remove')->assertOk()->assertJson(['removed' => 1]);

    expect(User::query()->whereKey($portal->getKey())->exists())->toBeFalse()
        ->and(User::query()->whereKey($other->getKey())->exists())->toBeTrue()
        ->and(User::query()->whereKey($plain->getKey())->exists())->toBeTrue();
});

it('answers 404 on /_testing/portal-accounts/remove without the marker and removes nothing', function () {
    bootE2eInvitationImage($this->root);
    $portal = User::factory()->create();
    Identity::query()->create(['user_id' => $portal->getKey(), 'method' => 'header', 'provider_key' => '', 'subject' => 'e2e-0123456789']);
    unlink($this->root.'/'.E2eImage::MARKER);

    $this->getJson('/_testing/portal-accounts/remove')->assertNotFound();

    expect(User::query()->whereKey($portal->getKey())->exists())->toBeTrue();
});
