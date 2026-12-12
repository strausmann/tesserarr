<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Mfa\SecurityAction;
use App\Models\User;
use Tests\Support\Mail\TestKeys;

/*
| Carry-over from task 10a: the mail settings and the account's PGP key are
| security changes (ConfirmationProof, task 11). The mail account decides
| through which server invitations and recovery links go out, the key whether
| mail to the account is encrypted. Without a fresh second factor for exactly
| that change: refused, nothing changed, nothing logged as done.
|
| Not protected, on purpose: the page, the server lookup, the poll of a device
| sign-in and the return of a code sign-in (they continue a sign-in a
| confirmed request started) and the test mail; they change nothing.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->withConfirmedEmail('operator@example.invalid')->create();
});

it('refuses every change of the mail settings without a fresh second factor', function (string $method, string $uri, array $body) {
    $before = AuditEntry::query()->count();

    $this->actingAs($this->operator)->from('/settings/mail')->call($method, $uri, $body)
        ->assertRedirect('/settings/mail')->assertSessionHasErrors('confirmation');
    $this->actingAs($this->operator)->call($method, $uri, $body, server: ['HTTP_ACCEPT' => 'application/json'])
        ->assertForbidden()->assertJson(['error' => 'confirmation_required', 'action' => 'mail_settings']);

    expect(AuditEntry::query()->count())->toBe($before)
        ->and(DB::table('mail_accounts')->count())->toBe(0)
        ->and(DB::table('app_settings')->where('key', 'like', 'mail.%')->count())->toBe(0);
})->with([
    'smtp' => ['PUT', '/settings/mail/smtp', ['host' => 'smtp.example.org', 'port' => 587, 'encryption' => 'starttls', 'from_address' => 'tesserarr@example.org']],
    'device sign-in' => ['POST', '/settings/mail/device', []],
    'code sign-in' => ['POST', '/settings/mail/code', ['client_id' => 'tesserarr']],
    'token or password' => ['POST', '/settings/mail/secret', ['method' => 'token', 'secret' => 'not-a-real-one']],
    'policy' => ['PUT', '/settings/mail/policy', ['without_key' => 'withhold', 'allow_private_hosts' => true]],
    'disconnect' => ['DELETE', '/settings/mail', []],
]);

it('saves the smtp account with a fresh second factor for this change, once', function () {
    $body = ['host' => 'smtp.example.org', 'port' => 587, 'encryption' => 'starttls', 'from_address' => 'tesserarr@example.org'];

    $this->actingAs($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::MailSettings))
        ->from('/settings/mail')->put('/settings/mail/smtp', $body)->assertSessionHasNoErrors();
    // The proof is used up: the next change needs a new one.
    $this->from('/settings/mail')->put('/settings/mail/smtp', [...$body, 'port' => 465])->assertSessionHasErrors('confirmation');

    expect(DB::table('mail_accounts')->value('smtp_port'))->toBe(587);
});

it('does not take a proof of another change for the mail settings', function () {
    $this->actingAs($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::PgpKey))
        ->from('/settings/mail')->put('/settings/mail/policy', ['without_key' => 'withhold', 'allow_private_hosts' => false])
        ->assertSessionHasErrors('confirmation');
});

it('refuses to set or remove the own pgp key without a fresh second factor', function () {
    [$key] = TestKeys::pair();
    $user = User::factory()->create();

    $this->actingAs($user)->from('/account')->put('/account/pgp-key', ['pgp_public_key' => $key])->assertSessionHasErrors('confirmation');
    expect($user->refresh()->pgp_fingerprint)->toBeNull();

    $this->withSession(confirmedFor($user, SecurityAction::PgpKey))->from('/account')
        ->put('/account/pgp-key', ['pgp_public_key' => $key])->assertSessionHasNoErrors();
    expect($user->refresh()->pgp_fingerprint)->not->toBeNull();

    $this->from('/account')->delete('/account/pgp-key')->assertSessionHasErrors('confirmation');
    expect($user->refresh()->pgp_fingerprint)->not->toBeNull();

    $this->withSession(confirmedFor($user, SecurityAction::PgpKey))->from('/account')->delete('/account/pgp-key')->assertSessionHasNoErrors();
    expect($user->refresh()->pgp_fingerprint)->toBeNull();
});
