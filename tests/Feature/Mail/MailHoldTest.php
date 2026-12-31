<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Mail\ConfirmEmailMail;
use App\Mail\MailSetup;
use App\Mail\MailSetupFailed;
use App\Mail\OutgoingMail;
use App\Mail\SignInPausedMail;
use App\Mail\WithoutKeyPolicy;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailConfirmation;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Mail\WithheldNotice;

use function Tests\Support\closedPort;
use function Tests\Support\readySmtpAccount;

/*
| Mail held back after a restore (ADR-0034): the owner and the operator can see
| it, and the owner can choose to go on without a key.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->user = User::factory()->create();
    DB::table('users')->where('id', $this->user->id)->update(['mail_held_at' => now()]);
    $this->user->refresh();
});

function releases(): int
{
    return AuditEntry::query()->where('action', AuditAction::PgpHoldReleased->value)->count();
}

it('tells owner and operator the same about whether going on without a key helps', function (WithoutKeyPolicy $policy, bool $releasable) {
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, $policy->value, Actor::console());
    $operator = User::factory()->operator()->create();

    $this->actingAs($this->user)->get('/account')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mailHold.releasable', $releasable));
    $this->actingAs($operator)->get('/users/'.$this->user->id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mailHold.releasable', $releasable));

    DB::table('users')->where('id', $this->user->id)->update(['mail_held_at' => null]);
    $this->actingAs($this->user->refresh())->get('/account')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mailHold', null));
    $this->actingAs($operator)->get('/users/'.$this->user->id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mailHold', null));
})->with([[WithoutKeyPolicy::SendPlain, true], [WithoutKeyPolicy::Withhold, false]]);

it('offers going on without a key exactly when that lets a mail out', function (WithoutKeyPolicy $policy) {
    // Ties what the pages say to what the mail code does.
    config(['mail.default' => 'tesserarr']);
    readySmtpAccount(closedPort());
    Mail::fake();
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, $policy->value, Actor::console());
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::console());
    $releasable = WithoutKeyPolicy::releaseHelps(app(Settings::class));
    DB::table('users')->where('id', $this->user->id)->update(['mail_held_at' => null]);

    rescue(fn () => app(EmailConfirmation::class)->request($this->user->refresh(), 'sam@example.invalid', Actor::user($this->user)), report: false);

    expect(Mail::queued(ConfirmEmailMail::class)->isNotEmpty())->toBe($releasable);
})->with([WithoutKeyPolicy::SendPlain, WithoutKeyPolicy::Withhold]);

it('lets the owner go on without a key, after a fresh confirmation', function () {
    $this->actingAs($this->user)->delete('/account/pgp-key/hold');
    expect(WithoutKeyPolicy::heldBack($this->user->id))->toBeTrue()->and(releases())->toBe(0);

    $this->actingAs($this->user)->withSession(confirmedFor($this->user, SecurityAction::PgpKey))
        ->delete('/account/pgp-key/hold')->assertRedirect();

    expect(WithoutKeyPolicy::heldBack($this->user->id))->toBeFalse()->and(releases())->toBe(1);

    // Nothing held, nothing to release or to log.
    $this->actingAs($this->user->refresh())->withSession(confirmedFor($this->user, SecurityAction::PgpKey))
        ->delete('/account/pgp-key/hold')->assertRedirect();
    expect(releases())->toBe(1);
});

it('names the hold, not a broken key or the setting, when the test mail is refused', function (WithoutKeyPolicy $policy) {
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, $policy->value, Actor::console());
    config(['mail.default' => 'tesserarr']);
    readySmtpAccount(closedPort());
    Mail::fake();
    $operator = User::factory()->operator()->withConfirmedEmail('owner@example.invalid')->create();
    DB::table('users')->where('id', $operator->id)->update(['mail_held_at' => now()]);

    expect(fn () => app(MailSetup::class)->sendTest($operator->refresh(), Actor::user($operator)))
        ->toThrow(fn (MailSetupFailed $failed) => expect($failed->reason)->toBe('held'));
    expect(trans('mail.error.held'))->not->toBe('mail.error.held')
        ->and(trans('mail.error.held', locale: 'de'))->not->toBe('mail.error.held');
    Mail::assertNothingSent();
})->with([WithoutKeyPolicy::SendPlain, WithoutKeyPolicy::Withhold]);

it('does not tell the console that a mail was sent when it is held back', function () {
    config(['mail.default' => 'tesserarr']);
    readySmtpAccount(closedPort());
    Mail::fake();
    $owner = User::factory()->withConfirmedEmail('owner@example.invalid')->create();
    DB::table('users')->where('id', $owner->id)->update(['mail_held_at' => now()]);

    $this->artisan('tesserarr:invite:recovery', ['username' => $owner->username, '--mail' => true])
        ->expectsOutputToContain('mail without one is withheld')
        ->doesntExpectOutputToContain('queued for mail')
        ->assertSuccessful();
    Mail::assertNotQueued(RecoveryInvitationMail::class);
    WithheldNotice::assert('held');
});

it('does not queue a mail for a held account, and says so', function () {
    config(['mail.default' => 'tesserarr']);
    readySmtpAccount(closedPort());
    Mail::fake();
    $mail = fn () => (new SignInPausedMail($this->user->username, '12:00', null, false))->forAccount($this->user->id);

    expect(app(OutgoingMail::class)->queue('sam@example.invalid', 'en', $mail()))->toBeFalse();
    Mail::assertNothingQueued();

    DB::table('users')->where('id', $this->user->id)->update(['mail_held_at' => null]);
    expect(app(OutgoingMail::class)->queue('sam@example.invalid', 'en', $mail()))->toBeTrue();
    Mail::assertQueued(SignInPausedMail::class, 1);
});
