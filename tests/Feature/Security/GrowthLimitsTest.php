<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Http\Controllers\Tokens\TokenPageController;
use App\Invitations\InvitationPruner;
use App\Mfa\SecurityAction;
use App\Mfa\StorePasskeyForLiveSession;
use App\Models\User;
use App\Session\StartSession;
use App\Tokens\InvalidTokenRequest;
use App\Tokens\TokenIssuer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Passkeys\VirtualAuthenticator;

/*
| What one visitor or one account can make the server keep: sessions of visitors, tokens, passkeys and old
| invitations.
*/

function sessionRows(): int
{
    return DB::table('sessions')->count();
}

/** The values of the one stored session. */
function storedSession(): array
{
    return (array) json_decode((string) Crypt::decrypt((string) base64_decode((string) DB::table('sessions')->sole()->payload, true)), true);
}

function invitationRow(array $with): int
{
    return (int) DB::table('invitations')->insertGetId($with + [
        'token_hash' => hash('sha256', (string) mt_rand().uniqid()), 'kind' => 'access', 'created_by_actor' => '{"type":"cli","id":null,"label":null}',
        'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

beforeEach(function () {
    config(['session.driver' => 'database']);
});

it('starts only so many sessions per address for visitors without a cookie', function () {
    for ($i = 0; $i < StartSession::NEW_SESSIONS_PER_MINUTE; $i++) {
        $this->get('/login')->assertOk();
    }
    $rows = sessionRows();

    $this->get('/login')->assertTooManyRequests()->assertHeader('Retry-After');
    expect(sessionRows())->toBe($rows);

    // Another address is not affected.
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.44'])->get('/login')->assertOk();
});

it('does not count a browser that has its cookie', function () {
    $cookie = $this->get('/login')->assertOk()->getCookie(config('session.cookie'));

    for ($i = 0; $i <= StartSession::NEW_SESSIONS_PER_MINUTE; $i++) {
        $this->withCookie((string) config('session.cookie'), (string) $cookie?->getValue())->get('/login')->assertOk();
    }
    expect(sessionRows())->toBe(1);
});

it('keeps no query of the page a visitor was on', function () {
    $this->get('/login?'.str_repeat('a', 1500))->assertOk();

    expect(storedSession()['_previous']['url'])->toEndWith('/login');
});

it('keeps the query of the page a signed-in account was on', function () {
    $this->actingAs(User::factory()->operator()->create(), 'web')->get('/tokens?page=2')->assertOk();

    expect(storedSession()['_previous']['url'])->toEndWith('/tokens?page=2');
});

it('keeps the page to open after the sign-in, with a query only while it is short', function (string $query, string $kept) {
    $this->get('/tokens?'.$query)->assertRedirect(route('login'));

    expect(storedSession()['url']['intended'])->toEndWith($kept);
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
    invitationRow(['created_by_actor' => json_encode(['type' => 'token', 'id' => $operator->id, 'label' => (string) $first->getKey()])]);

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

    $options = $this->getJson(route('passkey.registration-options'))->assertOk()->json('options');
    $this->postJson(route('passkey.store'), ['name' => 'Laptop', 'credential' => (new VirtualAuthenticator)->register($options)])
        ->assertStatus(422)->assertSee('already has 20 passkeys');

    expect($user->passkeys()->count())->toBe(StorePasskeyForLiveSession::MAX_PASSKEYS);
});

it('deletes invitations that ended long ago, and only those', function () {
    $long = now()->subDays(InvitationPruner::RETENTION_DAYS + 1);
    $short = now()->subDays(InvitationPruner::RETENTION_DAYS - 1);
    $account = User::factory()->create();

    $gone = [
        invitationRow(['expires_at' => $long]),
        invitationRow(['revoked_at' => $long]),
        invitationRow(['redeemed_at' => $long]),
    ];
    $kept = [
        invitationRow(['expires_at' => $short]),
        // Revoked lately, although it expired long before.
        invitationRow(['expires_at' => $long, 'revoked_at' => $short]),
        // The invitation an account came from.
        invitationRow(['redeemed_at' => $long, 'redeemed_by_user_id' => $account->id]),
        // Still open.
        invitationRow([]),
        // The newest access invitation that was not revoked: the setup checklist reads it.
        invitationRow(['expires_at' => $long]),
    ];

    expect(app(InvitationPruner::class)->prune())->toBe(count($gone))
        ->and(DB::table('invitations')->orderBy('id')->pluck('id')->all())->toBe($kept);
});
