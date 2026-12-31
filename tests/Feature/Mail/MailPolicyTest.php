<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Mail\InvitationMail;
use App\Mail\MailDelivery;
use App\Mail\MailSetup;
use App\Mail\MailSetupFailed;
use App\Mail\RecipientKey;
use App\Mail\RecoveryInvitationMail;
use App\Mail\WithoutKeyPolicy;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailConfirmation;
use App\Privacy\EmailKeyUnusable;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Mail\TestKeys;
use Tests\Support\Mail\WithheldNotice;

use function Tests\Support\closedPort;
use function Tests\Support\readySmtpAccount;

/*
| Where an invitation is mailed from (task 10a): the dialog and the token API
| take an address and a key, the console --mail and --pgp-key, a recovery
| goes to the account's own address. The key of an account is its own
| business: it sets and removes it under "My account" and never gets it back.
*/

beforeEach(function () {
    config(['mail.default' => 'tesserarr']);
    readySmtpAccount(closedPort());
    Mail::fake();
    $this->operator = User::factory()->operator()->create();
    $this->client = fn (User $as) => $this->actingAs($as, 'web')->withHeader('X-Requested-With', 'tesserarr');
});

it('defaults to sending plain text and reads only a known policy', function () {
    expect(WithoutKeyPolicy::current(app(Settings::class)))->toBe(WithoutKeyPolicy::SendPlain);
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, 'shred', Actor::cli('test'));
    expect(WithoutKeyPolicy::current(app(Settings::class)))->toBe(WithoutKeyPolicy::SendPlain);
});

it('mails an invitation from the dialog with an address and a key', function () {
    [$public] = TestKeys::pair();

    ($this->client)($this->operator)->postJson('/api/v1/app/invitations', ['days' => 7, 'email' => 'sam@example.invalid', 'pgp_public_key' => $public])
        ->assertCreated()->assertJsonPath('mail', 'encrypted');

    Mail::assertQueued(InvitationMail::class, fn (InvitationMail $mail) => $mail->hasTo('sam@example.invalid') && $mail->pgpKey !== null);
});

it('refuses a key that cannot encrypt, and a key without an address, before issuing', function () {
    [$signOnly] = TestKeys::pair('sign-only');
    [$public] = TestKeys::pair();
    $before = DB::table('invitations')->count();

    ($this->client)($this->operator)->postJson('/api/v1/app/invitations', ['days' => 7, 'email' => 'sam@example.invalid', 'pgp_public_key' => $signOnly])
        ->assertUnprocessable()->assertJsonValidationErrors(['pgp_public_key' => __('pgp.invalid.no_encryption_key')]);
    ($this->client)($this->operator)->postJson('/api/v1/app/invitations', ['days' => 7, 'pgp_public_key' => $public])
        ->assertUnprocessable()->assertJsonValidationErrors(['email']);
    ($this->client)($this->operator)->postJson('/api/v1/app/invitations', ['days' => 7, 'email' => 'not an address'])
        ->assertUnprocessable()->assertJsonValidationErrors(['email']);

    expect(DB::table('invitations')->count())->toBe($before);
    Mail::assertNothingQueued();
});

it('reports a withheld mail to the dialog', function () {
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, 'withhold', Actor::cli('test'));

    ($this->client)($this->operator)->postJson('/api/v1/app/invitations', ['days' => 7, 'email' => 'sam@example.invalid'])
        ->assertCreated()->assertJsonPath('mail', 'withheld');
    Mail::assertNothingQueued();
});

it('mails a recovery invitation from the user detail only when asked to', function () {
    $owner = User::factory()->withConfirmedEmail('owner@example.invalid')->create();

    ($this->client)($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::RecoveryLink))->postJson('/api/v1/app/invitations', ['user' => $owner->id, 'days' => 1])
        ->assertCreated()->assertJsonPath('mail', 'none');
    // The owner is told that a link exists (ADR-0030); the link itself is not mailed.
    Mail::assertNotQueued(RecoveryInvitationMail::class);

    ($this->client)($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::RecoveryLink))->postJson('/api/v1/app/invitations', ['user' => $owner->id, 'days' => 1, 'send_mail' => true])
        ->assertCreated()->assertJsonPath('mail', 'plain');
    Mail::assertQueued(RecoveryInvitationMail::class, fn (RecoveryInvitationMail $mail) => $mail->hasTo('owner@example.invalid'));

    $without = User::factory()->create();
    ($this->client)($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::RecoveryLink))->postJson('/api/v1/app/invitations', ['user' => $without->id, 'days' => 1, 'send_mail' => true])
        ->assertCreated()->assertJsonPath('mail', 'no_address');
});

it('keeps the recovery link when the account key expired since it was stored', function () {
    [$expired] = TestKeys::pair('expired');
    $owner = User::factory()->withConfirmedEmail('owner@example.invalid')->create();
    $owner->forceFill(['pgp_public_key' => $expired])->save();

    ($this->client)($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::RecoveryLink))->postJson('/api/v1/app/invitations', ['user' => $owner->id, 'days' => 1, 'send_mail' => true])
        ->assertCreated()->assertJsonPath('mail', 'key_invalid')->assertJsonStructure(['url']);
    Mail::assertNotQueued(RecoveryInvitationMail::class);
    expect(AuditEntry::query()->where('action', AuditAction::MailWithheldNoKey->value)->latest('id')->first()?->context)->toMatchArray(['reason' => 'expired']);
});

it('mails an invitation from the token api', function () {
    $token = $this->operator->createToken('bot', ['invitations.create'])->plainTextToken;

    $this->withToken($token)->postJson('/api/v1/invitations', ['email' => 'sam@example.invalid'])
        ->assertCreated()->assertJsonPath('mail', 'plain');
    $this->withToken($token)->postJson('/api/v1/invitations', [])
        ->assertCreated()->assertJsonPath('mail', 'none');
    Mail::assertQueued(InvitationMail::class, 1);
});

it('mails an invitation from the console with --mail and --pgp-key, never printing the address', function () {
    [$public] = TestKeys::pair();
    $file = tempnam(sys_get_temp_dir(), 'key');
    file_put_contents((string) $file, $public);

    $this->artisan('tesserarr:invite', ['--mail' => 'sam@example.invalid', '--pgp-key' => $file])
        ->expectsOutputToContain('PGP/MIME encrypted')
        ->doesntExpectOutputToContain('sam@example.invalid')
        ->assertSuccessful();
    $this->artisan('tesserarr:invite', ['--pgp-key' => $file])->expectsOutputToContain('--pgp-key needs --mail')->assertFailed();
    $this->artisan('tesserarr:invite', ['--mail' => 'nope'])->expectsOutputToContain('not an email address')->assertFailed();
    $this->artisan('tesserarr:invite', ['--mail' => 'sam@example.invalid', '--pgp-key' => '/nonexistent/key.asc'])->expectsOutputToContain('cannot be read')->assertFailed();
    file_put_contents((string) $file, 'garbage');
    $this->artisan('tesserarr:invite', ['--mail' => 'sam@example.invalid', '--pgp-key' => $file])->expectsOutputToContain('(unreadable)')->assertFailed();
    @unlink((string) $file);

    Mail::assertQueued(InvitationMail::class, 1);
});

it('sends nothing unencrypted to an account that is held back, although mail without a key is sent', function () {
    $owner = User::factory()->operator()->withConfirmedEmail('owner@example.invalid')->create();
    DB::table('users')->where('id', $owner->id)->update(['mail_held_at' => now()]);
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));

    ($this->client)($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::RecoveryLink))->postJson('/api/v1/app/invitations', ['user' => $owner->id, 'days' => 1, 'send_mail' => true])
        ->assertCreated()->assertJsonPath('mail', 'withheld');
    Mail::assertNotQueued(RecoveryInvitationMail::class);
    WithheldNotice::assert('held');

    $new = User::factory()->create();
    DB::table('users')->where('id', $new->id)->update(['mail_held_at' => now()]);
    expect(fn () => app(EmailConfirmation::class)->request($new->fresh(), 'new@example.invalid', Actor::user($new)))
        ->toThrow(EmailKeyUnusable::class, __('account.email.key_held'))
        ->and(fn () => app(MailSetup::class)->sendTest($owner->fresh(), Actor::user($owner)))
        ->toThrow(MailSetupFailed::class);
    Mail::assertNothingSent();
});

it('mails a recovery invitation from the console with --mail', function () {
    $owner = User::factory()->withConfirmedEmail('owner@example.invalid')->create();

    $this->artisan('tesserarr:invite:recovery', ['username' => $owner->username, '--mail' => true])
        ->expectsOutputToContain('queued for mail')->assertSuccessful();
    Mail::assertQueued(RecoveryInvitationMail::class, 1);

    $none = User::factory()->create();
    $this->artisan('tesserarr:invite:recovery', ['username' => $none->username, '--mail' => true])
        ->expectsOutputToContain('no confirmed address')->assertSuccessful();
});

it('sets and removes the own pgp key, shows its fingerprint and never sends the key back', function () {
    [$public] = TestKeys::pair();
    $user = User::factory()->create();
    $base = (int) (AuditEntry::query()->max('id') ?? 0);

    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::PgpKey))->put('/account/pgp-key', ['pgp_public_key' => $public])->assertSessionHasNoErrors();
    $user->refresh();
    $fingerprint = RecipientKey::fromArmored($public)->fingerprint;
    // Encrypted, and the fingerprint is nowhere in the row: it would lead to the same person.
    expect(DB::table('users')->where('id', $user->id)->value('pgp_public_key'))->not->toContain('BEGIN PGP')
        ->and(Schema::hasColumn('users', 'pgp_fingerprint'))->toBeFalse()
        ->and(strtoupper((string) json_encode(DB::table('users')->where('id', $user->id)->first())))->not->toContain($fingerprint);

    $page = $this->actingAs($user)->get('/account')->assertOk();
    $page->assertInertia(fn (Assert $p) => $p->where('pgp.fingerprint', $fingerprint));
    expect($page->getContent())->not->toContain('BEGIN PGP PUBLIC KEY');

    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::PgpKey))->delete('/account/pgp-key')->assertSessionHasNoErrors();
    expect($user->refresh()->pgp_public_key)->toBeNull()->and($user->pgp_key_facts)->toBeNull()->and(RecipientKey::factsOf('not a key')?->reason)->toBe('unreadable');

    $logged = AuditEntry::query()->where('id', '>', $base)->whereIn('action', [AuditAction::PgpKeySet->value, AuditAction::PgpKeyRemoved->value])->get();
    expect($logged)->toHaveCount(2)
        ->and(json_encode($logged->pluck('context')))->not->toContain('BEGIN PGP')->not->toContain($fingerprint);
});

it('refuses a key that cannot encrypt for the own account', function (string $kind, string $reason) {
    [$public] = TestKeys::pair($kind);

    $this->actingAs($someone = User::factory()->create())->withSession(confirmedFor($someone, SecurityAction::PgpKey))->put('/account/pgp-key', ['pgp_public_key' => $public])
        ->assertSessionHasErrors(['pgp_public_key' => __("pgp.invalid.{$reason}")]);
})->with([['expired', 'expired'], ['revoked', 'revoked'], ['sign-only', 'no_encryption_key']]);

it('names every delivery in both languages and in the client', function () {
    // A source check, because the client's allowlist (resources/js/lib/invitations.ts)
    // has no runtime link to the enum: a new case that the client maps to
    // "none" hides the notice (Codex, PR 200). It reads text, not behaviour;
    // a case named only in a comment would pass.
    $client = (string) file_get_contents(resource_path('js/lib/invitations.ts'));
    foreach (MailDelivery::cases() as $delivery) {
        expect($client)->toContain("'{$delivery->value}'");
        if ($delivery !== MailDelivery::None) {
            foreach (['en', 'de'] as $locale) {
                expect(json_decode((string) file_get_contents(lang_path("{$locale}.json")), true))->toHaveKey("invitations.mail.{$delivery->value}");
            }
        }
    }
});
