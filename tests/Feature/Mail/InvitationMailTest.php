<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Invitations\IssuedInvitation;
use App\Mail\InvitationMail;
use App\Mail\InvitationMailer;
use App\Mail\MailDelivery;
use App\Mail\MailDeliveryFailed;
use App\Mail\RecipientKey;
use App\Mail\RecoveryInvitationMail;
use App\Mail\WithoutKeyPolicy;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Mail\SmtpSink;
use Tests\Support\Mail\TestKeys;

use function Tests\Support\closedPort;
use function Tests\Support\fakeJmapServer;
use function Tests\Support\readyJmapAccount;
use function Tests\Support\readySmtpAccount;

/*
| Invitation mail (task 10a): over the account of the settings page, by SMTP
| or JMAP, PGP/MIME encrypted per recipient, withheld or sent in plain text
| without a key as the operator decides. The link, the address and the key
| reach no log, no audit entry and no stored row in plain text.
*/

beforeEach(function () {
    config(['mail.default' => 'tesserarr', 'queue.default' => 'sync']);
    $this->base = (int) (AuditEntry::query()->max('id') ?? 0);
});

function issueAccessInvitation(): IssuedInvitation
{
    return app(InvitationService::class)->issue(Actor::console());
}

function invitationMailer(): InvitationMailer
{
    return app(InvitationMailer::class);
}

/** The mail text with the transfer encoding undone. */
function mailText(string $raw): string
{
    return quoted_printable_decode($raw);
}

/** The headers and the body a reader sees, without what differs per send (ids, dates, boundaries). */
function comparable(string $raw): string
{
    $text = mailText(str_replace("\r\n", "\n", $raw));
    $text = preg_replace('/^(Message-ID|Date|X-[A-Za-z-]+):.*$/mi', '', $text) ?? '';

    return trim(preg_replace("/\n+/", "\n", $text) ?? '');
}

it('sends an invitation over smtp and over jmap with the same content', function () {
    $issued = issueAccessInvitation();

    $sink = new SmtpSink;
    readySmtpAccount($sink->port);
    expect(invitationMailer()->send($issued, 'sam@example.invalid', null, Actor::console()))->toBe(MailDelivery::Plain);
    $smtp = (string) $sink->received();
    $sink->stop();

    fakeJmapServer();
    readyJmapAccount();
    invitationMailer()->send($issued, 'sam@example.invalid', null, Actor::console());
    $upload = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->first(fn (Request $r) => str_contains($r->url(), '/jmap/upload/'));

    expect(mailText($smtp))->toContain($issued->url)->toContain('From: Tesserarr <tesserarr@example.org>')
        ->and(comparable($upload?->body() ?? ''))->toBe(comparable($smtp));
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer EXAMPLE_jmap_secret_value'));
});

it('maps a jmap method error to a classified MailDeliveryFailed without echoing the server text', function () {
    fakeJmapServer(['method-error.json']);
    readyJmapAccount();

    expect(fn () => (new InvitationMail('https://tesserarr.example.org/invite#EXAMPLE_x', '2026-12-08', 'Media NAS'))->to('sam@example.invalid')->send(app('mail.manager')))
        ->toThrow(function (MailDeliveryFailed $e) {
            expect($e->getMessage())->not->toContain('fire')->not->toContain('alice@example.com')->not->toContain('sam@example.invalid');
        });
});

it('turns an smtp refusal and an unreachable smtp server into MailDeliveryFailed without the recipient', function (string $mode) {
    $sink = $mode === 'closed' ? null : new SmtpSink($mode);
    readySmtpAccount($sink?->port ?? closedPort());

    expect(fn () => (new InvitationMail('https://tesserarr.example.org/invite#EXAMPLE_x', '2026-12-08', 'Media NAS'))->to('sam@example.invalid')->send(app('mail.manager')))
        ->toThrow(function (MailDeliveryFailed $e) {
            expect($e->getMessage())->not->toContain('sam@example.invalid')->not->toContain('rejected')
                ->and($e->getPrevious())->toBeNull();
        });
    $sink?->stop();
})->with(['server error' => 'reject', 'network error' => 'closed']);

it('refuses to send while the account needs a new sign-in instead of falling back', function () {
    readyJmapAccount('oauth', ['state' => 'reauth_required']);
    Http::preventStrayRequests();

    expect(fn () => (new InvitationMail('https://tesserarr.example.org/invite#EXAMPLE_x', '2026-12-08', 'Media NAS'))->to('sam@example.invalid')->send(app('mail.manager')))
        ->toThrow(MailDeliveryFailed::class);
    Http::assertNothingSent();
});

it('says the mail account needs a new sign-in rather than that none is set up', function () {
    readyJmapAccount('oauth', ['state' => 'reauth_required']);
    Mail::fake();

    expect(invitationMailer()->send(issueAccessInvitation(), 'sam@example.invalid', null, Actor::console()))->toBe(MailDelivery::ReauthRequired);
    Mail::assertNothingQueued();
    $this->artisan('tesserarr:invite', ['--mail' => 'sam@example.invalid'])
        ->expectsOutputToContain('the mail account needs a new sign-in')
        ->assertSuccessful();
});

it('withholds the mail and logs mail_withheld_no_key when the policy is withhold and no key exists', function () {
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, WithoutKeyPolicy::Withhold->value, Actor::cli('test'));
    readySmtpAccount(closedPort());
    Mail::fake();
    $issued = issueAccessInvitation();

    expect(invitationMailer()->send($issued, 'sam@example.invalid', null, Actor::console()))->toBe(MailDelivery::Withheld);

    Mail::assertNothingQueued();
    Mail::assertNothingSent();
    $entry = AuditEntry::query()->where('id', '>', $this->base)->where('action', AuditAction::MailWithheldNoKey->value)->sole();
    expect($entry->subject_type)->toBe('invitation')->and((int) $entry->subject_id)->toBe($issued->invitation->id)
        ->and(json_encode($entry->context))->not->toContain('sam@example.invalid');
});

it('sends plain when the policy is send_plain and no key exists', function () {
    readySmtpAccount(closedPort());
    Mail::fake();
    $issued = issueAccessInvitation();

    expect(WithoutKeyPolicy::current(app(Settings::class)))->toBe(WithoutKeyPolicy::SendPlain)
        ->and(invitationMailer()->send($issued, 'sam@example.invalid', null, Actor::console()))->toBe(MailDelivery::Plain);

    Mail::assertQueued(InvitationMail::class, fn (InvitationMail $mail) => $mail->hasTo('sam@example.invalid') && $mail->pgpKey === null && $mail->url === $issued->url);
    expect(AuditEntry::query()->where('id', '>', $this->base)->where('action', AuditAction::InvitationMailed->value)->sole()->context)->toMatchArray(['encrypted' => false]);
});

it('sends encrypted when a key is given, also under withhold', function () {
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, WithoutKeyPolicy::Withhold->value, Actor::cli('test'));
    readySmtpAccount(closedPort());
    Mail::fake();
    [$public] = TestKeys::pair();

    expect(invitationMailer()->send(issueAccessInvitation(), 'sam@example.invalid', RecipientKey::fromArmored($public), Actor::console()))->toBe(MailDelivery::Encrypted);
    Mail::assertQueued(InvitationMail::class, fn (InvitationMail $mail) => $mail->pgpKey === trim($public));
});

it('sends nothing without an address or without a transport', function () {
    Mail::fake();

    expect(invitationMailer()->send(issueAccessInvitation(), null, null, Actor::console()))->toBe(MailDelivery::None)
        ->and(invitationMailer()->send(issueAccessInvitation(), 'sam@example.invalid', null, Actor::console()))->toBe(MailDelivery::NoTransport);
    Mail::assertNothingQueued();
});

it('mails a recovery invitation to the confirmed address of the account, encrypted to its key', function () {
    readySmtpAccount(closedPort());
    Mail::fake();
    [$public] = TestKeys::pair();
    $owner = User::factory()->withConfirmedEmail('owner@example.invalid')->create();
    $owner->forceFill(['pgp_public_key' => $public, 'pgp_fingerprint' => RecipientKey::fromArmored($public)->fingerprint])->save();
    $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $owner);

    expect(invitationMailer()->send($issued, null, null, Actor::console()))->toBe(MailDelivery::Encrypted);
    Mail::assertQueued(RecoveryInvitationMail::class, fn (RecoveryInvitationMail $mail) => $mail->hasTo('owner@example.invalid') && $mail->pgpKey === trim($public) && $mail->username === $owner->username);
});

it('keeps the address and the key out of the invitation row', function () {
    readySmtpAccount(closedPort());
    Mail::fake();
    [$public] = TestKeys::pair();
    $issued = issueAccessInvitation();
    invitationMailer()->send($issued, 'sam@example.invalid', RecipientKey::fromArmored($public), Actor::console());

    $row = json_encode(DB::table('invitations')->where('id', $issued->invitation->id)->first());
    expect($row)->not->toContain('sam@example.invalid')->not->toContain('BEGIN PGP');
});

it('encrypts queued invitation mail in jobs and failed_jobs and keeps the address out of failed_jobs.exception', function () {
    config(['queue.default' => 'database']);
    $sink = new SmtpSink('reject');
    readySmtpAccount($sink->port);
    $issued = issueAccessInvitation();
    $token = $issued->plainToken;

    invitationMailer()->send($issued, 'sam@example.invalid', null, Actor::console());
    $payload = (string) DB::table('jobs')->value('payload');
    expect($payload)->not->toContain('sam@example.invalid')->not->toContain($token);

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);
    $sink->stop();

    $failed = DB::table('failed_jobs')->first(['payload', 'exception']);
    expect($failed)->not->toBeNull()
        ->and((string) $failed->payload)->not->toContain('sam@example.invalid')->not->toContain($token)
        ->and((string) $failed->exception)->toContain(MailDeliveryFailed::class)
        ->not->toContain('sam@example.invalid')->not->toContain('Recipient address rejected');
});

it('never writes the invitation url into logs or audit entries', function () {
    $log = storage_path('logs/mail-probe-'.bin2hex(random_bytes(4)).'.log');
    config(['logging.default' => 'probe', 'logging.channels.probe' => ['driver' => 'single', 'path' => $log, 'level' => 'debug']]);
    $sink = new SmtpSink;
    readySmtpAccount($sink->port);
    $issued = issueAccessInvitation();

    invitationMailer()->send($issued, 'sam@example.invalid', null, Actor::console());
    $sink->stop();
    // The failing path writes its log line as well.
    readySmtpAccount(closedPort());
    try {
        invitationMailer()->send(issueAccessInvitation(), 'sam@example.invalid', null, Actor::console());
    } catch (MailDeliveryFailed) {
        // logged by the queue in production; here the exception is enough
    }
    logger()->debug('probe end');

    $logged = is_file($log) ? (string) file_get_contents($log) : '';
    $audit = json_encode(AuditEntry::query()->where('id', '>', $this->base)->get()->map->only(['action', 'context', 'subject_type', 'subject_id']));
    expect($logged)->toContain('probe end')
        ->not->toContain($issued->plainToken)->not->toContain('sam@example.invalid')
        ->and($audit)->not->toContain($issued->plainToken)->not->toContain($issued->url)->not->toContain('sam@example.invalid');
    @unlink($log);
});
