<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Helpers for the tests of second factors (task 12). Loaded by tests/Pest.php.
*/

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Mfa\ConfirmationProofs;
use App\Mfa\MfaPolicy;
use App\Mfa\ProofKind;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Settings\Settings;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\Support\Passkeys\VirtualAuthenticator;

/** An account whose only role is a custom one with exactly $permissions. */
function accountWithCustomRole(Permission ...$permissions): User
{
    $role = Role::create(['name' => 'custom-'.bin2hex(random_bytes(4)), 'guard_name' => Roles::GUARD]);
    $role->syncPermissions(Permission::values($permissions));
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function everybodyNeedsMfa(bool $on): void
{
    app(Settings::class)->set(MfaPolicy::SETTING, $on, Actor::cli('test'));
}

/** Gives $user a confirmed authenticator app; returns its secret, for codes of the current window. */
function withConfirmedTotp(User $user): string
{
    $secret = (new Google2FA)->generateSecretKey();
    $user->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();

    return $secret;
}

/** The TOTP code of $secret for the current window. */
function totpCode(string $secret): string
{
    return (new Google2FA)->getCurrentOtp($secret);
}

/**
 * Registers a passkey for $user through Fortify's routes, signed in as
 * $user, with a proof issued directly (the confirmation is tested elsewhere).
 */
function registerPasskeyFor(User $user, ?VirtualAuthenticator $authenticator = null): VirtualAuthenticator
{
    $authenticator ??= new VirtualAuthenticator;
    test()->actingAs($user);
    app(ConfirmationProofs::class)->issue(session()->driver(), $user, SecurityAction::AddPasskey, ProofKind::Passkey);
    $options = test()->getJson(route('passkey.registration-options'))->assertOk()->json('options');
    test()->postJson(route('passkey.store'), ['name' => 'Laptop', 'credential' => $authenticator->register($options)])->assertSuccessful();

    return $authenticator;
}
