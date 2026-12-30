<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mail\InvalidRecipientKey;
use App\Mail\InvitationMail;
use App\Mail\InvitationMailer;
use App\Mail\KeyCheck;
use App\Mail\KeyCheckFailed;
use App\Mail\KeyFacts;
use App\Mail\MailDelivery;
use App\Mail\MailSetup;
use App\Mail\MailSetupFailed;
use App\Mail\RecipientKey;
use App\Mail\RecoveryInvitationMail;
use App\Mail\UncheckedKeys;
use App\Models\User;
use App\Privacy\PiiEncrypter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Mail\FlakyTransport;
use Tests\Support\Mail\TestKeys;

use function Tests\Support\closedPort;
use function Tests\Support\readySmtpAccount;

/*
| Around the check of a public key in its own process: what that process
| inherits, how many run at once, what happens when one does not come to an end,
| and the stored keys of which nothing is noted yet.
*/

/** A KeyCheck whose process runs $code instead of the check. */
function checkThatRuns(string $code, float $seconds = 5.0): KeyCheck
{
    $script = (string) tempnam(sys_get_temp_dir(), 'key-check-');
    file_put_contents($script, "<?php {$code}");
    register_shutdown_function(static fn () => is_file($script) && unlink($script));

    return new KeyCheck($seconds, $script);
}

/** Every check of this test fails without saying anything about the key. */
function checksDoNotEnd(): void
{
    app()->instance(KeyCheck::class, checkThatRuns('exit(3);'));
}

/** An account with $armored as its key and nothing noted of it. */
function uncheckedAccount(string $armored): User
{
    $user = User::factory()->create();
    $user->forceFill(['pgp_public_key' => trim($armored), 'pgp_key_facts' => null])->save();

    return $user;
}

function factsColumn(User $user): ?KeyFacts
{
    return $user->fresh()?->pgpKeyFacts();
}

it('starts the check without what this process holds in its environment', function () {
    putenv('P27_PROBE_PUTENV=probe-value');
    $_ENV['P27_PROBE_ENV'] = 'probe-value';
    $_SERVER['P27_PROBE_SERVER'] = 'probe-value';
    putenv('APP_KEY_PROBE=probe-value');
    $_SERVER['APP_KEY_PROBE'] = 'probe-value';

    try {
        // The process answers with the names it sees, in the place of the fingerprint.
        $facts = checkThatRuns('$names = array_keys(getenv() + $_ENV + $_SERVER); echo json_encode(["facts" => ["reason" => null, "fingerprint" => implode(",", $names)]]);')->facts('unused');
    } finally {
        putenv('P27_PROBE_PUTENV');
        putenv('APP_KEY_PROBE');
        unset($_ENV['P27_PROBE_ENV'], $_SERVER['P27_PROBE_SERVER'], $_SERVER['APP_KEY_PROBE']);
    }
    $names = explode(',', (string) $facts->fingerprint);

    expect($names)->toContain('PATH')
        ->not->toContain('P27_PROBE_PUTENV')->not->toContain('P27_PROBE_ENV')->not->toContain('P27_PROBE_SERVER')->not->toContain('APP_KEY_PROBE')
        ->not->toContain('APP_KEY')->not->toContain('DB_PASSWORD')->not->toContain('DB_HOST');
});

it('runs no more checks at once than it has slots, and frees a slot when a check ends', function () {
    $held = [];
    foreach (range(0, KeyCheck::SLOTS - 2) as $slot) {
        $held[] = $lock = Cache::lock("pgp-key-check:console:{$slot}", 60);
        expect($lock->get())->toBeTrue();
    }
    $check = new KeyCheck(wait: 0.3);
    [$public] = TestKeys::pair();

    // The one free slot serves one check after the other.
    expect($check->facts(trim($public))->reason)->toBeNull()
        ->and($check->facts(trim($public))->reason)->toBeNull();

    $last = Cache::lock('pgp-key-check:console:'.(KeyCheck::SLOTS - 1), 60);
    expect($last->get())->toBeTrue();
    try {
        expect(fn () => $check->facts(trim($public)))->toThrow(KeyCheckFailed::class, 'Too many');
        app()->instance(KeyCheck::class, $check);
        expect(fn () => RecipientKey::fromArmored($public))->toThrow(InvalidRecipientKey::class, '(busy)');
    } finally {
        $last->release();
        foreach ($held as $lock) {
            $lock->release();
        }
    }
});

it('refuses a key that is handed in, but not a stored one, when the check does not come to an end', function () {
    checksDoNotEnd();
    [$public] = TestKeys::pair();

    expect(fn () => RecipientKey::fromArmored($public))->toThrow(InvalidRecipientKey::class, '(too_costly)')
        ->and(RecipientKey::factsOf($public))->toBeNull();
    expect(RecipientKey::assertUsable($public))->toBe(trim($public));

    // The recovery mail of an account with that key is queued with the key: the worker encrypts or sends nothing.
    readySmtpAccount(closedPort());
    Mail::fake();
    $owner = User::factory()->withConfirmedEmail('owner@example.invalid')->create();
    $owner->forceFill(['pgp_public_key' => trim($public)])->save();
    $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $owner);

    expect(app(InvitationMailer::class)->send($issued, null, null, Actor::console()))->toBe(MailDelivery::Encrypted);
    Mail::assertQueued(RecoveryInvitationMail::class, fn (RecoveryInvitationMail $mail) => $mail->pgpKey === trim($public));
});

it('tries a mail again when the check does not come to an end, and never sends it in plain text', function (bool $recovers) {
    config(['queue.default' => 'database', 'mail.default' => 'flaky', 'mail.mailers.flaky' => ['transport' => 'flaky']]);
    Mail::extend('flaky', fn () => new FlakyTransport);
    FlakyTransport::reset();
    [$public] = TestKeys::pair();
    Mail::to('sam@example.invalid')->queue(new InvitationMail('https://tesserarr.example.org/invitation#EXAMPLE', '2026-12-31 10:00 UTC', 'Tesserarr', $public));
    checksDoNotEnd();

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);

    // Back in the queue for a later attempt.
    expect(FlakyTransport::$seen)->toBeEmpty()->and(DB::table('jobs')->count())->toBe(1)->and(DB::table('failed_jobs')->count())->toBe(0);
    if ($recovers) {
        app()->forgetInstance(KeyCheck::class);
    }
    foreach ([31, 121] as $seconds) {
        $this->travel($seconds)->seconds();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 3]);
    }

    expect(DB::table('jobs')->count())->toBe(0);
    if ($recovers) {
        expect(FlakyTransport::$seen)->toHaveCount(1)->and(DB::table('failed_jobs')->count())->toBe(0);
    } else {
        expect(FlakyTransport::$seen)->toBeEmpty()
            ->and((string) DB::table('failed_jobs')->value('exception'))->toContain('key_check')->not->toContain('sam@');
    }
})->with(['the next attempt goes out' => [true], 'no attempt comes to an end' => [false]]);

it('names the key check as the cause of a test mail that did not go out', function () {
    readySmtpAccount(closedPort());
    [$public] = TestKeys::pair();
    $operator = User::factory()->withConfirmedEmail('operator@example.invalid')->create();
    $operator->forceFill(['pgp_public_key' => trim($public)])->save();
    checksDoNotEnd();

    expect(fn () => app(MailSetup::class)->sendTest($operator, Actor::user($operator)))
        ->toThrow(MailSetupFailed::class, '(key_check)')
        ->and(__('mail.error.key_check'))->not->toBe('mail.error.key_check');
});

it('notes what a stored key says, a few per run of the scheduler', function () {
    [$public] = TestKeys::pair();
    [$expired] = TestKeys::pair('expired');
    $good = uncheckedAccount($public);
    $old = uncheckedAccount($expired);
    $odd = uncheckedAccount("-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nAAAA\n-----END PGP PUBLIC KEY BLOCK-----");

    $this->artisan('tesserarr:pgp:check-keys')->expectsOutputToContain('Checked 3 key(s).')->assertSuccessful();

    expect(factsColumn($good)?->state())->toBe('usable')
        ->and(factsColumn($old)?->state())->toBe('expired')
        ->and(factsColumn($odd)?->state())->toBe('unreadable');
});

it('leaves a key unchecked when its check does not come to an end or it cannot be decrypted', function () {
    [$public] = TestKeys::pair();
    $user = uncheckedAccount($public);
    $broken = uncheckedAccount($public);
    DB::table('users')->where('id', $broken->id)->update(['pgp_public_key' => 'not a ciphertext']);
    checksDoNotEnd();

    expect(app(UncheckedKeys::class)->check())->toBe(0)->and(factsColumn($user))->toBeNull();

    app()->forgetInstance(KeyCheck::class);

    expect(app(UncheckedKeys::class)->check())->toBe(1)
        ->and(factsColumn($user)?->state())->toBe('usable')
        ->and(DB::table('users')->where('id', $broken->id)->value('pgp_key_facts'))->toBeNull();
});

it('does not note facts for a key that was written anew while it was checked', function () {
    [$public] = TestKeys::pair();
    $user = uncheckedAccount($public);
    $read = (string) DB::table('users')->where('id', $user->id)->value('pgp_public_key');
    // A rotation of the PII key, or the owner, writes the column between the check and the note.
    DB::table('users')->where('id', $user->id)->update(['pgp_public_key' => app(PiiEncrypter::class)->encrypt(trim($public))]);

    expect(app(UncheckedKeys::class)->record($user->id, $read, new KeyFacts(null, 'A')))->toBeFalse()
        ->and(factsColumn($user))->toBeNull();
});

it('shows a stored key as unchecked while nothing is noted of it', function () {
    [$public] = TestKeys::pair();
    $user = uncheckedAccount($public);

    $this->actingAs($user)->get('/account')->assertInertia(fn (Assert $page) => $page
        ->where('pgp.state', 'unchecked')->where('pgp.fingerprint', null));
});

it('upgrades from the old column without reading any key', function () {
    // The schema before the migration, with a stored key that cannot be decrypted.
    Schema::table('users', function (Blueprint $table): void {
        $table->dropColumn('pgp_key_facts');
        $table->string('pgp_fingerprint', 64)->nullable();
    });
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['pgp_public_key' => 'not a ciphertext', 'pgp_fingerprint' => str_repeat('A', 40)]);
    app()->instance(KeyCheck::class, checkThatRuns('throw new RuntimeException("no check during the upgrade");'));
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    (require database_path('migrations/2026_12_30_270000_replace_pgp_fingerprint_with_key_facts.php'))->up();
    $reads = array_filter($queries, static fn (string $sql) => str_contains($sql, 'from "users"'));

    expect($reads)->toBeEmpty()
        ->and(Schema::hasColumn('users', 'pgp_fingerprint'))->toBeFalse()
        ->and(DB::table('users')->where('id', $user->id)->value('pgp_key_facts'))->toBeNull();
});
