<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Http\Middleware\SetLocale;
use App\Identity\AccountThrottle;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Identity\LoginResolver;
use App\Identity\PlaceholderHash;
use App\Models\User;
use App\Privacy\BlindIndex;
use App\Settings\Settings;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

/*
| Sign-in with a username or a confirmed account address and the password
| (task 11, Spec 16.16): LoginResolver finds the account, a placeholder hash
| keeps the work equal when none matches, and every throttle key is an HMAC.
*/

function signIn(string $login, string $password = 'password', string $ip = '192.0.2.10'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->post(route('login.store'), ['login' => $login, 'password' => $password]);
}

it('signs in with username and password without any email', function () {
    $user = User::factory()->create(['username' => 'sam']);

    signIn('sam')->assertRedirect();

    $this->assertAuthenticatedAs($user);
    // The session carries the account's sign-in number: it lasts past the next request.
    auth()->forgetGuards();
    $this->get('/account')->assertOk();
    $this->assertAuthenticatedAs($user);
    expect($user->refresh()->email)->toBeNull();
});

it('signs in with a confirmed account address and the password', function () {
    $user = User::factory()->withConfirmedEmail('sam@example.org')->create();

    signIn('Sam@Example.org')->assertRedirect();

    $this->assertAuthenticatedAs($user);
});

it('rejects an unconfirmed account address as sign-in name', function () {
    $user = User::factory()->create();
    // As EmailConfirmation::request leaves it: reserved and waiting for the link.
    DB::table('users')->where('id', $user->id)->update([
        'pending_email_bidx' => BlindIndex::of('wait@example.org'),
        'pending_email_reserved_until' => now()->addDay(),
    ]);
    DB::table('account_email_claims')->insert(['bidx' => BlindIndex::of('wait@example.org'), 'user_id' => $user->id, 'kind' => 'pending', 'reserved_until' => now()->addDay()]);

    signIn('wait@example.org')->assertSessionHasErrors('login');
    $this->assertGuest();

    // An address stored without its confirmation time counts as little.
    $other = User::factory()->create();
    DB::table('users')->where('id', $other->id)->update(['email_bidx' => BlindIndex::of('half@example.org'), 'email_confirmed_at' => null]);

    signIn('half@example.org')->assertSessionHasErrors('login');
    $this->assertGuest();
});

it('answers an unknown address and a wrong password with the same message and status', function () {
    User::factory()->create(['username' => 'sam']);

    // The session stores the flashed error bag as an array.
    $errors = fn (): array => (array) session('errors.default.messages');
    $unknown = signIn('nobody@example.org');
    $unknownErrors = $errors();
    $this->flushSession();
    $wrong = signIn('sam', 'wrong-password');
    $wrongErrors = $errors();

    expect($unknown->status())->toBe($wrong->status())
        ->and($unknownErrors)->toBe($wrongErrors)
        ->and($unknownErrors)->toHaveKey('login');
    $this->assertGuest();
});

it('calls Hash::check exactly once when no user matches', function (string $login) {
    User::factory()->create(['username' => 'sam']);
    User::factory()->create(['username' => 'locked-one', 'locked_at' => now()]);
    app(PlaceholderHash::class)->value();

    $real = app('hash');
    $spy = new class($real) implements Hasher
    {
        public int $checks = 0;

        public function __construct(private Hasher $inner) {}

        public function info($hashedValue)
        {
            return $this->inner->info($hashedValue);
        }

        public function make(#[SensitiveParameter] $value, array $options = [])
        {
            return $this->inner->make($value, $options);
        }

        public function check(#[SensitiveParameter] $value, $hashedValue, array $options = [])
        {
            $this->checks++;

            return $this->inner->check($value, $hashedValue, $options);
        }

        public function needsRehash($hashedValue, array $options = [])
        {
            return $this->inner->needsRehash($hashedValue, $options);
        }

        public function verifyConfiguration($value)
        {
            return true;
        }
    };
    app()->instance('hash', $spy);
    Hash::swap($spy);

    signIn($login);

    expect($spy->checks)->toBe(1);
    $this->assertGuest();
})->with([
    'unknown username' => ['nobody'],
    'unknown address' => ['nobody@example.org'],
    'locked account' => ['locked-one'],
]);

it('hashes the placeholder with the current bcrypt cost and makes it again after a cost change', function () {
    Hash::forgetDrivers();
    config(['hashing.bcrypt.rounds' => 5]);
    Cache::forget(PlaceholderHash::CACHE_KEY);
    $first = app(PlaceholderHash::class)->value();
    expect(password_get_info($first)['options']['cost'])->toBe(5);

    Hash::forgetDrivers();
    config(['hashing.bcrypt.rounds' => 6]);
    $second = app(PlaceholderHash::class)->value();
    expect(password_get_info($second)['options']['cost'])->toBe(6)
        ->and($second)->not->toBe($first);
});

it('throttles per login and address, per login across addresses and per address across logins', function () {
    User::factory()->create(['username' => 'sam']);

    // 5 a minute for one login from one address.
    foreach (range(1, 5) as $i) {
        signIn('sam', 'wrong')->assertStatus(302);
    }
    signIn('sam', 'wrong')->assertTooManyRequests();
    // Another address may still try that login.
    signIn('sam', 'wrong', '192.0.2.11')->assertStatus(302);

    // 20 an hour for one login across addresses.
    $this->travel(2)->minutes();
    foreach (range(12, 25) as $i) {
        signIn('sam', 'wrong', "192.0.2.{$i}")->assertStatus(302);
    }
    signIn('sam', 'wrong', '192.0.2.99')->assertTooManyRequests();

    // 30 a minute from one address across logins.
    $this->travel(2)->hours();
    foreach (range(1, 30) as $i) {
        signIn("someone{$i}", 'wrong', '198.51.100.7')->assertStatus(302);
    }
    signIn('someone-else', 'wrong', '198.51.100.7')->assertTooManyRequests();
});

it('counts attempts by username and by confirmed address against one limit of the account', function () {
    // The minute limit counts per calendar minute: pinned, so that the attempts cannot straddle two.
    $this->travelTo(now()->startOfMinute());

    // Security review of task 11: the two names of an account must not double
    // its attempts. Past the limit the account answers like a wrong password,
    // even to the right one (task review I1: no 429 that names the owner).
    $user = User::factory()->withConfirmedEmail('sam@example.org')->create(['username' => 'sam']);

    foreach (['sam', 'sam@example.org', 'SAM', 'Sam@Example.org', 'sam'] as $name) {
        signIn($name, 'wrong')->assertStatus(302);
    }

    // Neither name has reached its own limit; the account has.
    signIn('sam@example.org')->assertRedirect()->assertSessionHasErrors('login');
    signIn('sam')->assertSessionHasErrors('login');
    $this->assertGuest();

    // A minute later the account signs in again.
    $this->travel(61)->seconds();
    signIn('sam@example.org')->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

it('answers the same for the address of a throttled username and any other address', function () {
    // Task review I1 (the reviewer's probe): with the 5 attempts of a known
    // username used up, the address of that account must not answer
    // differently from a foreign or an unknown address.
    User::factory()->withConfirmedEmail('sam@example.org')->create(['username' => 'sam']);
    User::factory()->withConfirmedEmail('kim@example.org')->create(['username' => 'kim']);
    foreach (range(1, 5) as $i) {
        signIn('sam', 'wrong')->assertStatus(302);
    }
    signIn('sam', 'wrong')->assertTooManyRequests();

    $answer = function (string $login): array {
        test()->flushSession();
        $response = signIn($login, 'wrong');

        return [$response->status(), session('errors.default.messages.login')];
    };
    $own = $answer('sam@example.org');
    expect($own[0])->toBe(302)
        ->and($own[1])->not->toBeEmpty()
        ->and($answer('kim@example.org'))->toBe($own)
        ->and($answer('nobody@example.org'))->toBe($own);

    // Over the hour (20 attempts of the username from 20 addresses), probed from a 21st.
    $this->travel(2)->minutes();
    foreach (range(1, 15) as $i) {
        signIn('sam', 'wrong', "198.51.100.{$i}")->assertStatus(302);
    }
    signIn('sam', 'wrong', '198.51.100.99')->assertTooManyRequests();
    $probe = fn (string $login) => signIn($login, 'wrong', '203.0.113.9')->status();
    expect($probe('sam@example.org'))->toBe(302)
        ->and($probe('kim@example.org'))->toBe(302)
        ->and($probe('nobody@example.org'))->toBe(302);
});

it('shares one limit across spellings of an unknown address', function () {
    foreach (['nobody@example.org', 'Nobody@Example.org', ' NOBODY@EXAMPLE.ORG ', 'nobody@EXAMPLE.org', 'NoBody@example.ORG'] as $spelling) {
        signIn($spelling, 'wrong')->assertStatus(302);
    }

    signIn('nobody@example.org', 'wrong')->assertTooManyRequests();
    // The answer before the limit was the same as for a known account (see above): no hint which exists.
});

it('stores no login name or address in cache keys', function () {
    // As in production (CACHE_STORE=database). The limiter is a singleton
    // made with the store of the test environment and holds the named
    // limiters, so only its store is replaced.
    config(['cache.default' => 'database']);
    $database = Cache::store('database');
    (fn () => $this->cache = $database)->call(app(RateLimiter::class));
    User::factory()->withConfirmedEmail('sam@example.org')->create(['username' => 'samwise']);

    signIn('sam@example.org', 'wrong');
    signIn('samwise', 'wrong');
    signIn('Nobody@Example.org', 'wrong');

    $keys = DB::table('cache')->pluck('key')->implode("\n");
    expect(strtolower($keys))->not->toContain('sam@example.org')
        // The account's key is an HMAC of its id, never the id (security review of task 11).
        ->not->toContain('user|')
        ->not->toContain('username|')
        ->not->toContain('samwise')
        ->not->toContain('nobody')
        ->not->toContain('example.org')
        // Fortify's counter of failed attempts and the route limits did write here.
        ->and($keys)->toContain('fortify-login:')->toContain(':timer');
});

it('treats usernames case- and normalisation-insensitively', function () {
    // "jürgen" stored in NFC; signed in with NFD and in capitals.
    $user = User::factory()->create(['username' => Normalizer::normalize('jürgen', Normalizer::FORM_C)]);

    signIn(Normalizer::normalize('JÜRGEN', Normalizer::FORM_D))->assertRedirect();

    $this->assertAuthenticatedAs($user);
});

it('refuses a disabled login method with 403 and no hint which accounts exist', function () {
    User::factory()->create(['username' => 'sam']);
    app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Password), false, Actor::console());

    $known = signIn('sam');
    $unknown = signIn('nobody');

    $known->assertForbidden();
    $unknown->assertForbidden();
    // The page names a nonce of its own answer (ADR-0023); the nonce is the one thing that may differ.
    $withoutNonce = fn (string $html): string => (string) preg_replace('/nonce="[^"]*"/', 'nonce=""', $html);
    expect($withoutNonce((string) $known->getContent()))->toBe($withoutNonce((string) $unknown->getContent()));
    $this->assertGuest();

    // The passkey sign-in is switched off the same way.
    app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Passkey), false, Actor::console());
    $this->get(route('passkey.login-options'))->assertForbidden();
    $this->postJson(route('passkey.login'), ['credential' => []])->assertForbidden();
});

it('shows only the enabled sign-in methods on the sign-in page', function () {
    app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Password), false, Actor::console());

    $this->get('/login')->assertOk()->assertInertia(fn ($page) => $page->component('auth/Login')
        ->where('methods.password', false)
        ->where('methods.passkey', true)
        ->has('passkeys.rp_id'));
});

it('rotates the session id after login', function () {
    User::factory()->create(['username' => 'sam']);
    $this->get('/login');
    $before = session()->getId();

    signIn('sam');

    $this->assertAuthenticated();
    expect(session()->getId())->not->toBe($before);
});

it('resolves a username or a confirmed address, never an unconfirmed one', function () {
    $sam = User::factory()->create(['username' => 'sam']);
    $mail = User::factory()->withConfirmedEmail('kim@example.org')->create();

    $resolver = app(LoginResolver::class);
    expect($resolver->resolve('SAM')?->id)->toBe($sam->id)
        ->and($resolver->resolve(' kim@example.org ')?->id)->toBe($mail->id)
        ->and($resolver->resolve('nobody@example.org'))->toBeNull()
        ->and($resolver->resolve(''))->toBeNull();
});

it('labels the field "Username or email" / "Benutzername oder E-Mail"', function () {
    $label = fn (string $language) => $this->withHeader('Accept-Language', $language)->get('/login')->viewData('page')['props']['translations']['login.name'] ?? null;

    expect($label('en'))->toBe('Username or email')
        ->and($label('de'))->toBe('Benutzername oder E-Mail');
    // The page shows that key as the label of the field named "login".
    // The formatter puts the attributes of a long tag on lines of their own.
    expect(file_get_contents(resource_path('js/pages/auth/Login.svelte')))->toMatch("/name=\"login\"\s+label=\{t\('login\.name'\)\}/");
});

it('lets a guest choose the language of the sign-in page', function () {
    $this->withHeader('Accept-Language', 'en')->get('/login?lang=de')->assertCookie(SetLocale::COOKIE)
        ->assertInertia(fn ($page) => $page->where('locale', 'de'));
});

it('leaves no counter without expiry when a window runs out between an attempt and the success', function () {
    // Security review, round 1: a refund by decrement on a counter that
    // expired between the count and the success made, with ArrayStore (and
    // Redis INCR), a counter that never expires and locked the account for good.
    $user = User::factory()->create(['username' => 'sam']);
    $throttle = app(AccountThrottle::class);

    $window = AccountThrottle::window();
    expect($throttle->admit($user, 'sam', '192.0.2.10', $window))->toBeTrue();
    $this->travel(3601)->seconds(); // both windows over while the attempt runs
    $throttle->succeeded($user, 'sam', '192.0.2.10', $window);

    $storage = (fn () => $this->storage)->call(Cache::store()->getStore());
    $forever = collect($storage)->filter(fn (array $entry, string $key) => str_contains($key, 'sign-in-limit:') && $entry['expiresAt'] == 0);
    expect($forever)->toBeEmpty();

    // And the account is not held back.
    signIn('sam')->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

it('keeps the hourly limit of an account after a successful sign-in in between', function () {
    // Security review, round 1: a success resets only the minute of this
    // account from this address; the hour keeps its failures across
    // addresses. Operator decision 01.12.2026: the hour holds failed attempts
    // only, so the success itself does not count.
    $user = User::factory()->withConfirmedEmail('sam@example.org')->create(['username' => 'sam']);
    foreach (range(1, AccountThrottle::PER_HOUR - 1) as $i) {
        signIn('sam', 'wrong', "198.51.100.{$i}")->assertStatus(302);
    }

    signIn('sam', 'password', '203.0.113.1')->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($user);
    auth()->logout();
    $this->flushSession();

    // The success did not count: one more failure still gets its check ...
    expect(app(AccountThrottle::class)->failures($user, 'sam', AccountThrottle::window()))->toBe(AccountThrottle::PER_HOUR - 1);
    signIn('sam@example.org', 'wrong', '203.0.113.2')->assertSessionHasErrors('login');
    // ... and then the hour is used up, from any address, the right password included.
    signIn('sam@example.org', 'password', '203.0.113.3')->assertSessionHasErrors('login');
    $this->assertGuest();
});
