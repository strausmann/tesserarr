<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use const Tests\Support\MAIL_HOST;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Identity\Oidc\OidcProvider;
use App\Mail\MailAccount;
use App\Mail\MailSetup;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

use function Tests\Support\fakeJmapServer;
use function Tests\Support\fakeMailDns;
use function Tests\Support\mailAccount;
use function Tests\Support\pendingDiscovery;

/*
| A secret goes where it was given for. A stored SMTP password is used for the
| same server, port and user name over an encryption that is not weaker, a
| stored OIDC client secret for the same issuer; anything else asks for it
| again. A token or app password typed into the mail page is sent to the
| server the page showed, not to one that was looked up since.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->withConfirmedEmail('operator@example.invalid')->create();
    $this->as = fn () => $this->actingAs($this->operator, 'web')
        ->withSession(confirmedFor($this->operator, SecurityAction::MailSettings));
});

function smtpForm(array $changes = []): array
{
    return ['host' => 'smtp.example.org', 'port' => 587, 'encryption' => 'starttls', 'smtp_username' => 'tesserarr', 'password' => '', 'from_address' => 'tesserarr@example.org', 'from_name' => 'Media NAS', ...$changes];
}

/** A made-up password, so no scanner takes a literal for a credential. */
function storedSmtp(): string
{
    $password = bin2hex(random_bytes(8));
    mailAccount(['transport' => 'smtp', 'smtp_host' => 'smtp.example.org', 'smtp_port' => 587, 'smtp_encryption' => 'starttls', 'smtp_username' => 'tesserarr', 'smtp_password' => $password]);

    return $password;
}

it('asks for the smtp password again when it would go somewhere else', function (array $changes) {
    $stored = storedSmtp();

    ($this->as)()->put('/settings/mail/smtp', smtpForm($changes))->assertSessionHasErrors(['password' => __('mail.error.password_required')]);

    $account = MailAccount::current();
    expect($account->smtp_host)->toBe('smtp.example.org')
        ->and($account->smtp_port)->toBe(587)
        ->and($account->smtp_encryption)->toBe('starttls')
        ->and($account->smtp_username)->toBe('tesserarr')
        ->and($account->smtp_password)->toBe($stored)
        ->and(AuditEntry::query()->where('action', AuditAction::MailSettingsChanged->value)->latest('id')->first()?->outcome)->toBe(AuditOutcome::Denied);
})->with([
    'another server' => [['host' => 'smtp.example.net']],
    'another port' => [['port' => 25]],
    'another user name' => [['smtp_username' => 'somebody']],
    'weaker encryption' => [['encryption' => 'auto']],
]);

it('keeps the smtp password while it goes to the same server', function (array $changes) {
    $stored = storedSmtp();

    ($this->as)()->put('/settings/mail/smtp', smtpForm($changes))->assertSessionHasNoErrors();

    expect(MailAccount::current()->smtp_password)->toBe($stored);
})->with([
    'nothing changed' => [[]],
    'the sender changed' => [['from_name' => 'Other']],
    'the server written in capitals' => [['host' => 'SMTP.Example.ORG']],
    'stronger encryption' => [['encryption' => 'tls']],
]);

it('takes a new smtp password for a new server', function () {
    storedSmtp();
    $new = bin2hex(random_bytes(8));

    ($this->as)()->put('/settings/mail/smtp', smtpForm(['host' => 'smtp.example.net', 'password' => $new]))->assertSessionHasNoErrors();

    expect(MailAccount::current()->smtp_password)->toBe($new);
});

it('asks for the client secret again when the issuer of a provider changes', function () {
    $this->actingAs($this->operator);
    $proved = fn () => $this->withSession(confirmedFor($this->operator, SecurityAction::OidcProvider));
    $proved()->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();
    $provider = OidcProvider::query()->sole();
    $other = 'https://other-idp.example.net/';

    $proved()->put(route('settings.oidc.update', $provider), oidcForm(['issuer' => $other, 'client_secret' => '']))
        ->assertSessionHasErrors(['client_secret' => __('oidc.client_secret_required')]);
    expect($provider->fresh()?->issuer)->not->toBe($other);

    $proved()->put(route('settings.oidc.update', $provider), oidcForm(['issuer' => $other, 'client_secret' => 'another-synthetic-secret']))
        ->assertSessionHasNoErrors();
    expect($provider->fresh()?->issuer)->toBe($other)
        ->and($provider->fresh()?->client_secret)->toBe('another-synthetic-secret');
});

it('shows which server a token goes to and names it in the page', function () {
    pendingDiscovery(['discovery' => 'shown-to-the-page']);

    ($this->as)()->get('/settings/mail')->assertInertia(fn (Assert $page) => $page
        ->where('pending.session_url', MAIL_HOST.'/jmap/session')
        ->where('pending.discovery', 'shown-to-the-page'));
});

it('sends a token, a device or a code sign-in only to the server the page showed', function (string $route, array $form, string $field) {
    fakeMailDns();
    fakeJmapServer();
    // What the page showed, and what another look-up left behind since.
    pendingDiscovery(['discovery' => 'the-second-look-up']);

    ($this->as)()->post($route, [...$form, 'discovery' => 'the-first-look-up'])
        ->assertSessionHasErrors([$field => __('mail.error.server_changed')]);

    Http::assertNothingSent();
    ($this->as)()->post($route, $form)->assertSessionHasErrors($field);
    Http::assertNothingSent();
})->with([
    'token' => ['/settings/mail/secret', ['method' => 'token', 'secret' => 'EXAMPLE_value'], 'secret'],
    'device' => ['/settings/mail/device', [], 'device'],
    'code' => ['/settings/mail/code', ['client_id' => 'tesserarr'], 'code'],
]);

it('looks a server up anew with a new mark', function () {
    fakeMailDns();
    fakeJmapServer(extra: [MAIL_HOST.'/.well-known/*' => Http::response('', 404)]);
    $look = fn () => ($this->as)()->post('/settings/mail/discover', ['from_address' => 'tesserarr@example.org', 'session_url' => MAIL_HOST.'/jmap/session'])->assertSessionHasNoErrors();

    $look();
    $first = app(MailSetup::class)->pending(MailAccount::current())['discovery'] ?? null;
    $look();
    $second = app(MailSetup::class)->pending(MailAccount::current())['discovery'] ?? null;

    expect($first)->toBeString()->not->toBe('')->and($second)->not->toBe($first);
});
