<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Http\Controllers\Tokens\TokenPageController;
use App\Http\Middleware\LimitNewSessions;
use App\Http\Throttle\AddressKey;
use App\Invitations\InvitationPruner;
use App\Mfa\SecurityAction;
use App\Mfa\StorePasskeyForLiveSession;
use App\Models\User;
use App\Tokens\InvalidTokenRequest;
use App\Tokens\TokenIssuer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Passkeys\VirtualAuthenticator;

/*
| What one visitor or one account can make the server keep: sessions of visitors, tokens, passkeys and old
| invitations.
*/

function growthSessionRows(): int
{
    return DB::table('sessions')->count();
}

/** The values of the one stored session. */
function growthStoredSession(): array
{
    return (array) json_decode((string) Crypt::decrypt((string) base64_decode((string) DB::table('sessions')->sole()->payload, true)), true);
}

function growthInvitation(array $with): int
{
    return (int) DB::table('invitations')->insertGetId($with + [
        'token_hash' => hash('sha256', (string) mt_rand().uniqid()), 'kind' => 'access', 'created_by_actor' => '{"type":"cli","id":null,"label":null}',
        'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

beforeEach(function () {
    config(['session.driver' => 'database']);
});

/** Uses the share of this address up until $left new sessions remain of its minute. */
function leaveNewSessions(int $left, string $address = '127.0.0.1'): void
{
    $key = 'new-session:'.AddressKey::of($address);
    while (RateLimiter::remaining($key, LimitNewSessions::PER_MINUTE) > $left) {
        RateLimiter::hit($key);
    }
}

/** The id the session cookie of an answer names. */
function growthSessionId(TestResponse $response): string
{
    return (string) $response->getCookie((string) config('session.cookie'))?->getValue();
}

it('starts only so many sessions per address for visitors without a cookie', function () {
    leaveNewSessions(1);
    $this->get('/login')->assertOk();
    $rows = growthSessionRows();

    $this->get('/login')->assertTooManyRequests()->assertHeader('Retry-After');
    expect(growthSessionRows())->toBe($rows);

    // Another address is not affected.
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.44'])->get('/login')->assertOk();
});

it('says in the language of the browser how long to wait', function (string $language, string $sentence) {
    leaveNewSessions(0);

    $this->get('/login', ['Accept-Language' => $language])->assertTooManyRequests()->assertSee($sentence);
})->with([
    'English' => ['en', 'Too many requests'],
    'German' => ['de-DE', 'Zu viele Anfragen'],
]);

it('does not count a browser whose session is there', function () {
    $id = growthSessionId($this->get('/login')->assertOk());
    leaveNewSessions(0);

    $this->withCookie((string) config('session.cookie'), $id)->get('/login')->assertOk();
    expect(growthSessionRows())->toBe(1);
});

it('counts every new session the cookie of an ended one gets', function () {
    $id = growthSessionId($this->get('/login')->assertOk());
    $store = app('session')->driver();
    $store->setId($id);
    $store->start();
    $store->migrate(true);
    DB::table('sessions')->delete();
    leaveNewSessions(3);

    foreach (range(1, 3) as $i) {
        $this->withCookie((string) config('session.cookie'), $id)->get('/login')->assertOk();
    }
    expect(growthSessionRows())->toBe(3);

    $this->withCookie((string) config('session.cookie'), $id)->get('/login')->assertTooManyRequests();
    expect(growthSessionRows())->toBe(3);
});

it('counts the cookie of a session whose row is gone once, and keeps its id', function () {
    $id = growthSessionId($this->get('/login')->assertOk());
    DB::table('sessions')->delete();
    leaveNewSessions(1);

    foreach (range(1, 3) as $i) {
        $this->withCookie((string) config('session.cookie'), $id)->get('/login')->assertOk();
    }
    expect(DB::table('sessions')->pluck('id')->all())->toBe([$id]);

    DB::table('sessions')->delete();
    $this->withCookie((string) config('session.cookie'), $id)->get('/login')->assertTooManyRequests();
    expect(growthSessionRows())->toBe(0);
});

it('keeps no query of the page a visitor was on', function () {
    $this->get('/login?'.str_repeat('a', 1500))->assertOk();

    expect(growthStoredSession()['_previous']['url'])->toEndWith('/login');
});

it('keeps the query of the page a signed-in account was on', function () {
    $this->actingAs(User::factory()->operator()->create(), 'web')->get('/tokens?page=2')->assertOk();

    expect(growthStoredSession()['_previous']['url'])->toEndWith('/tokens?page=2');
});

it('keeps the page to open after the sign-in, with a query only while it is short', function (string $query, string $kept) {
    $this->get('/tokens?'.$query)->assertRedirect(route('login'));

    expect(growthStoredSession()['url']['intended'])->toEndWith($kept);
})->with([
    'a short query' => ['page=3', '/tokens?page=3'],
    'a long query' => ['page='.str_repeat('1', 3000), '/tokens'],
]);

it('issues no more tokens than an account may hold, and does not count expired ones', function () {
    $friend = User::factory()->withRole(Roles::USER)->create(['username' => 'sam']);
    $issue = fn () => app(TokenIssuer::class)->issue($friend, Actor::console(), 'script', [Permission::CatalogBrowse]);

    $friend->createToken('old', ['catalog.browse'], now()->subDay());
    for ($i = 1; $i < TokenIssuer::MAX_VALID; $i++) {
        $friend->createToken('t'.$i, ['catalog.browse']);
    }
    $last = $issue();

    expect($issue)->toThrow(InvalidTokenRequest::class, InvalidTokenRequest::LIMIT);

    $this->actingAs($friend, 'web')->withHeader('X-Requested-With', 'tesserarr')->withSession(confirmedFor($friend, SecurityAction::IssueToken))
        ->postJson('/api/v1/app/tokens', ['name' => 'one more', 'permissions' => ['catalog.browse'], 'expires' => '90'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => 'already has 100 tokens']);

    // Revoking is always possible, and makes room again.
    $this->deleteJson('/api/v1/app/tokens/'.$last->accessToken->getKey())->assertNoContent();
    expect($issue()->plainTextToken)->not->toBe('');
});

it('shows the tokens a page at a time and counts the open links with one query', function () {
    $operator = User::factory()->operator()->create(['username' => 'alex']);
    $first = $operator->createToken('first', ['invitations.create'])->accessToken;
    for ($i = 0; $i < TokenPageController::PER_PAGE; $i++) {
        $operator->createToken('t'.$i, ['catalog.browse']);
    }
    growthInvitation(['created_by_actor' => json_encode(['type' => 'token', 'id' => $operator->id, 'label' => (string) $first->getKey()])]);

    DB::enableQueryLog();
    $this->actingAs($operator, 'web')->get('/tokens')->assertInertia(fn (Assert $page) => $page
        ->has('tokens', TokenPageController::PER_PAGE)
        ->where('pager.total', TokenPageController::PER_PAGE + 1)
        ->where('pager.newer', null));
    expect(collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'from "invitations"')))->toHaveCount(1);

    $this->get('/tokens?page=2')->assertInertia(fn (Assert $page) => $page
        ->has('tokens', 1)
        ->where('tokens.0.name', 'first')
        ->where('tokens.0.open_invitations', 1)
        ->where('pager.older', null));
});

it('adds no more passkeys than an account may hold', function () {
    $user = User::factory()->create();
    for ($i = 0; $i < StorePasskeyForLiveSession::MAX_PASSKEYS; $i++) {
        DB::table('passkeys')->insert(['user_id' => $user->id, 'name' => 'p'.$i, 'credential_id' => rtrim(base64_encode('passkey-'.$i), '='), 'credential' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    }
    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::AddPasskey));

    // Refused before the device is asked to make a passkey it could not save.
    $this->getJson(route('passkey.registration-options'))->assertStatus(422)->assertSee('already has 20 passkeys')->assertJsonMissingPath('options');

    expect($user->passkeys()->count())->toBe(StorePasskeyForLiveSession::MAX_PASSKEYS);
});

it('refuses a passkey on saving when the account filled up after its options were made', function () {
    $user = User::factory()->create();
    $fill = function (int $from, int $to) use ($user): void {
        for ($i = $from; $i < $to; $i++) {
            DB::table('passkeys')->insert(['user_id' => $user->id, 'name' => 'p'.$i, 'credential_id' => rtrim(base64_encode('passkey-'.$i), '='), 'credential' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        }
    };
    $fill(0, StorePasskeyForLiveSession::MAX_PASSKEYS - 1);
    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::AddPasskey));
    $options = $this->getJson(route('passkey.registration-options'))->assertOk()->json('options');

    $fill(StorePasskeyForLiveSession::MAX_PASSKEYS - 1, StorePasskeyForLiveSession::MAX_PASSKEYS);

    $this->postJson(route('passkey.store'), ['name' => 'Laptop', 'credential' => (new VirtualAuthenticator)->register($options)])
        ->assertStatus(422)->assertSee('already has 20 passkeys');
    expect($user->passkeys()->count())->toBe(StorePasskeyForLiveSession::MAX_PASSKEYS);
});

it('switches no passkey on again beyond what an account may hold', function () {
    $user = User::factory()->create();
    for ($i = 0; $i <= StorePasskeyForLiveSession::MAX_PASSKEYS; $i++) {
        DB::table('passkeys')->insert(['user_id' => $user->id, 'name' => 'p'.$i, 'credential_id' => rtrim(base64_encode('passkey-'.$i), '='), 'credential' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    }
    $off = (int) DB::table('passkeys')->where('user_id', $user->id)->min('id');
    DB::table('passkeys')->where('id', $off)->update(['disabled_at' => now()]);

    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::AllowSignIn))
        ->post(route('account.switched-off.allow', ['way' => 'passkey', 'id' => $off]))->assertRedirect();

    expect(DB::table('passkeys')->where('id', $off)->value('disabled_at'))->not->toBeNull();
});

it('locks the owner before it counts the tokens of a command', function () {
    $friend = User::factory()->withRole(Roles::USER)->create(['username' => 'sam']);

    DB::enableQueryLog();
    app(TokenIssuer::class)->issue($friend, Actor::console(), 'script', [Permission::CatalogBrowse]);
    $queries = collect(DB::getQueryLog())->pluck('query');

    $lock = $queries->search(fn (string $query) => str_contains($query, 'from "users"') && str_ends_with($query, 'for update'));
    $count = $queries->search(fn (string $query) => str_contains($query, 'count(*)') && str_contains($query, 'personal_access_tokens'));
    expect($lock)->toBeInt()->and($count)->toBeInt()->toBeGreaterThan($lock);
});

it('deletes invitations that ended long ago, and only those', function () {
    $long = now()->subDays(InvitationPruner::RETENTION_DAYS + 1);
    $short = now()->subDays(InvitationPruner::RETENTION_DAYS - 1);
    $account = User::factory()->create();

    $gone = [
        growthInvitation(['expires_at' => $long]),
        growthInvitation(['revoked_at' => $long]),
        growthInvitation(['redeemed_at' => $long]),
        // A recovery of an account is not where the account came from.
        growthInvitation(['kind' => 'recovery', 'for_user_id' => $account->id, 'redeemed_at' => $long, 'redeemed_by_user_id' => $account->id]),
    ];
    $kept = [
        growthInvitation(['expires_at' => $short]),
        // Revoked lately, although it expired long before.
        growthInvitation(['expires_at' => $long, 'revoked_at' => $short]),
        // The invitation an account came from.
        growthInvitation(['redeemed_at' => $long, 'redeemed_by_user_id' => $account->id]),
        // Still open.
        growthInvitation([]),
        // The newest access invitation that was not revoked: the setup checklist reads it.
        growthInvitation(['expires_at' => $long]),
    ];

    expect(app(InvitationPruner::class)->prune())->toBe(count($gone))
        ->and(DB::table('invitations')->orderBy('id')->pluck('id')->all())->toBe($kept);
});
