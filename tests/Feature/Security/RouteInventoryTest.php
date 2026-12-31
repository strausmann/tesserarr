<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use const Tests\Support\MAIL_DISCOVERY;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Authorization\Roles;
use App\Connections\ConnectionKind;
use App\Http\Controllers\Admin\MailSettingsController;
use App\Http\Middleware\LimitRequestBody;
use App\Identity\AttachReason;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\Oidc\OidcProviderLogos;
use App\Invitations\InvitationService;
use App\Invitations\Reservation;
use App\Mail\ConfirmEmailMail;
use App\Mail\WithoutKeyPolicy;
use App\MediaShares\MediaShare;
use App\MediaShares\Plex\PlexImportPrefix;
use App\Mfa\ConfirmationProofs;
use App\Mfa\EnableTwoFactorWithoutFortifyCodes;
use App\Mfa\LiveSession;
use App\Mfa\ProofKind;
use App\Mfa\RecoveryCodes;
use App\Mfa\SecurityAction;
use App\Mfa\SignInEpoch;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailConfirmation;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJobs;
use App\Settings\Settings;
use App\Setup\SetupState;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Client\Factory;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Strausmann\JmapClient\Tests\Support as Jmap;
use Tests\Support\Mail\TestKeys;
use Tests\Support\Passkeys\VirtualAuthenticator;

use function Tests\Support\authGroupsOf;
use function Tests\Support\authorizationServerFixture;
use function Tests\Support\closedPort;
use function Tests\Support\fakeJmapServer;
use function Tests\Support\fakeMailDns;
use function Tests\Support\generalForm;
use function Tests\Support\isMutating;
use function Tests\Support\pendingDiscovery;
use function Tests\Support\readySmtpAccount;
use function Tests\Support\unauditedReason;

/*
| The route inventory (ADR-0007, Spec 12.10): every route belongs to exactly
| one of the groups web, session-api and token-api, and the prefix decides
| which: /api/v1/app/* is the session path, every other /api/v1/* the token
| path. Every route that changes something is marked audited and writes an
| entry; tests/Support/Routes.php names the few that do not, and why.
*/

/**
 * One call per audited route, as the route's owner would make it. `setup`
 * prepares what the call needs (and may write audit entries of its own: a
 * setting, a requested address); the entries are counted only after it.
 * `call` makes the request; `expect` names the entry the action itself must
 * write: its action and its subject (type and id, or null for "any id").
 * A new audited route without an entry here fails "writes an audit entry for
 * every mutating route".
 *
 * @return array<string, array{setup: Closure(): array<string, mixed>, call: Closure(array<string, mixed>): TestResponse, expect: Closure(array<string, mixed>): array{0: AuditAction, 1: string|null, 2: int|null}}>
 */
/** The session entry FirstFactorController reads (App\Invitations\Reservation::store). */
function reservationSession(Reservation $r): array
{
    return ['kind' => $r->kind->value, 'token_hash' => $r->tokenHash, 'secret' => $r->secret, 'account' => $r->accountId, 'until' => $r->until->getTimestamp(), 'username' => null];
}

function auditedRouteCalls(): array
{
    $app = fn (User $as) => test()->actingAs($as, 'web')->withHeader('X-Requested-With', 'tesserarr')->withSession(confirmedFor($as, ...SecurityAction::cases()));
    $operator = fn () => User::factory()->operator()->create();
    $friend = fn () => User::factory()->withRole(Roles::USER)->create();
    $addresses = fn () => app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    $onUser = fn (AuditAction $action) => fn (array $c) => [$action, 'user', (int) $c['user']->id];
    $onToken = fn (AuditAction $action) => fn (array $c) => [$action, 'token', (int) $c['token']->id];
    $invitation = fn () => app(InvitationService::class)->issue(Actor::cli('test'))->invitation;
    $invitationToken = fn () => app(InvitationService::class)->issue(Actor::cli('test'))->plainToken;
    $onInvitation = fn (AuditAction $action) => fn (array $c) => [$action, 'invitation', isset($c['invitation']) ? (int) $c['invitation']->id : null];
    // A fresh second factor for every security change (task 11, ConfirmationProof).
    $confirmed = fn (User $as) => test()->actingAs($as, 'web')->withSession(confirmedFor($as, ...SecurityAction::cases()));
    $onMail = fn (AuditAction $action) => fn () => [$action, 'mail_account', 1];
    $onRole = fn (AuditAction $action) => fn (array $c) => [$action, 'role', isset($c['role']) ? (int) $c['role']->id : null];

    return [
        'account.email' => [
            'setup' => function () use ($addresses, $friend) {
                $addresses();

                return ['user' => $friend()];
            },
            'call' => fn (array $c) => test()->actingAs($c['user'], 'web')->put('/account/email', ['email' => 'first@example.org']),
            'expect' => $onUser(AuditAction::EmailRequested),
        ],
        'account.email.resend' => [
            'setup' => function () use ($addresses, $friend) {
                $addresses();
                $user = $friend();
                app(EmailConfirmation::class)->request($user, 'waiting@example.org', Actor::user($user));

                return ['user' => $user];
            },
            'call' => fn (array $c) => test()->actingAs($c['user'], 'web')->post('/account/email/resend'),
            'expect' => $onUser(AuditAction::EmailRequested),
        ],
        'email.confirm' => [
            'setup' => function () use ($addresses, $friend) {
                $addresses();
                $user = $friend();
                app(EmailConfirmation::class)->request($user, 'confirm@example.org', Actor::user($user));
                $token = '';
                Mail::assertQueued(ConfirmEmailMail::class, function (ConfirmEmailMail $mail) use (&$token) {
                    $token = substr($mail->url, (int) strrpos($mail->url, '#') + 1);

                    return true;
                });

                return ['user' => $user, 'link' => $token];
            },
            'call' => fn (array $c) => test()->post('/email/confirm', ['token' => $c['link']]),
            'expect' => $onUser(AuditAction::EmailConfirmed),
        ],
        // Redemption with a first factor (task 11): the reservation of the
        // session is the proof; the entry names the new account.
        'invite.password' => [
            'setup' => fn () => ['reservation' => app(InvitationService::class)->reserve($invitationToken(), '192.0.2.70')],
            'call' => fn (array $c) => test()->withSession(['invitation.reservations.'.$c['reservation']->invitationId => reservationSession($c['reservation'])])
                ->post("/invite/{$c['reservation']->invitationId}/password", ['username' => 'newcomer', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1']),
            'expect' => fn () => [AuditAction::InvitationRedeemed, 'user', null],
        ],
        'invite.passkey' => [
            'setup' => fn () => ['reservation' => app(InvitationService::class)->reserve($invitationToken(), '192.0.2.71')],
            'call' => function (array $c) {
                $id = $c['reservation']->invitationId;
                $options = test()->withSession(['invitation.reservations.'.$id => reservationSession($c['reservation'])])
                    ->getJson("/invite/{$id}/passkey/options?username=keyholder")->json('options');

                return test()->postJson("/invite/{$id}/passkey", ['name' => 'Phone', 'credential' => (new VirtualAuthenticator)->register($options)]);
            },
            'expect' => fn () => [AuditAction::InvitationRedeemed, 'user', null],
        ],
        'profile.update' => [
            'setup' => fn () => ['user' => $friend()],
            'call' => fn (array $c) => test()->actingAs($c['user'], 'web')->patch('/settings/profile', ['username' => 'renamed', 'display_name' => 'Renamed']),
            'expect' => $onUser(AuditAction::UserRenamed),
        ],
        'user-password.update' => [
            'setup' => fn () => ['user' => $friend()],
            'call' => fn (array $c) => $confirmed($c['user'])->put('/settings/password', [
                'current_password' => 'password',
                'password' => 'a-new-passphrase-for-tests',
                'password_confirmation' => 'a-new-passphrase-for-tests',
            ]),
            'expect' => $onUser(AuditAction::PasswordChanged),
        ],
        'users.email' => [
            'setup' => fn () => ['user' => $friend(), 'operator' => $operator()],
            'call' => fn (array $c) => $confirmed($c['operator'])->put("/users/{$c['user']->id}/email", ['email' => 'set@example.org']),
            'expect' => $onUser(AuditAction::EmailRequested),
        ],
        'users.email.release' => [
            'setup' => function () use ($addresses, $friend, $operator) {
                $addresses();
                $user = $friend();
                app(EmailConfirmation::class)->request($user, 'pending@example.org', Actor::user($user));

                return ['user' => $user, 'operator' => $operator()];
            },
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->delete("/users/{$c['user']->id}/email/pending"),
            'expect' => $onUser(AuditAction::EmailReservationReleased),
        ],
        'users.role' => [
            'setup' => fn () => ['user' => $friend(), 'operator' => $operator()],
            'call' => fn (array $c) => $confirmed($c['operator'])->put("/users/{$c['user']->id}/role", ['role' => Roles::OPERATOR]),
            'expect' => $onUser(AuditAction::RoleAssigned),
        ],
        'users.destroy' => [
            'setup' => fn () => ['user' => $friend(), 'operator' => $operator()],
            'call' => fn (array $c) => $confirmed($c['operator'])->delete("/users/{$c['user']->id}"),
            'expect' => $onUser(AuditAction::UserRemoved),
        ],
        'users.lock' => [
            'setup' => fn () => ['user' => $friend(), 'operator' => $operator()],
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->post("/users/{$c['user']->id}/lock"),
            'expect' => $onUser(AuditAction::UserLocked),
        ],
        'users.unlock' => [
            'setup' => fn () => ['user' => User::factory()->create(['locked_at' => now()]), 'operator' => $operator()],
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->delete("/users/{$c['user']->id}/lock"),
            'expect' => $onUser(AuditAction::UserUnlocked),
        ],
        'roles.store' => [
            'setup' => fn () => ['operator' => $operator()],
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->post('/roles', ['name' => 'helpers', 'permissions' => ['catalog.browse']]),
            'expect' => $onRole(AuditAction::RoleCreated),
        ],
        'roles.update' => [
            'setup' => fn () => ['role' => Role::create(['name' => 'editors', 'guard_name' => Roles::GUARD]), 'operator' => $operator()],
            'call' => fn (array $c) => $confirmed($c['operator'])->put("/roles/{$c['role']->id}", ['permissions' => ['audit.view']]),
            'expect' => $onRole(AuditAction::RoleChanged),
        ],
        'roles.destroy' => [
            'setup' => fn () => ['role' => Role::create(['name' => 'leavers', 'guard_name' => Roles::GUARD]), 'operator' => $operator()],
            'call' => fn (array $c) => $confirmed($c['operator'])->delete("/roles/{$c['role']->id}"),
            'expect' => $onRole(AuditAction::RoleDeleted),
        ],
        'setup.skip' => [
            'setup' => fn () => ['operator' => $operator()],
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->post('/first-run/steps/mail/skip'),
            'expect' => fn () => [AuditAction::SetupStepSkipped, null, null],
        ],
        'setup.dismiss' => [
            'setup' => fn () => ['operator' => $operator()],
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->put('/first-run/card'),
            'expect' => fn () => [AuditAction::SetupDismissed, null, null],
        ],
        'setup.restore' => [
            'setup' => function () use ($operator) {
                app(SetupState::class)->dismiss(Actor::cli('test'));

                return ['operator' => $operator()];
            },
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->delete('/first-run/card'),
            'expect' => fn () => [AuditAction::SetupRestored, null, null],
        ],
        'connections.store' => [
            // Saving tests the typed values first: a service that answers (scoped to the hosts of this case).
            'setup' => function () use ($operator) {
                Http::fake(['http://sonarr*.example.invalid:8989/*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.1'), 200)]);

                return ['operator' => $operator()];
            },
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->post('/admin/connections', ['kind' => 'sonarr', 'slug' => 'sonarr-a', 'name' => 'Sonarr A', 'base_url' => 'http://sonarr.example.invalid:8989', 'api_key' => 'KEY-A']),
            'expect' => fn () => [AuditAction::ConnectionCreated, 'connection', null],
        ],
        'connections.update' => [
            'setup' => function () use ($operator) {
                Http::fake(['http://sonarr*.example.invalid:8989/*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.1'), 200)]);

                return ['operator' => $operator(), 'connection' => connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-b', 'name' => 'Sonarr B'])];
            },
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->put('/admin/connections/sonarr-b', ['slug' => 'sonarr-b', 'name' => 'Sonarr B2', 'base_url' => $c['connection']->base_url]),
            'expect' => fn (array $c) => [AuditAction::ConnectionChanged, 'connection', (int) $c['connection']->id],
        ],
        'connections.destroy' => [
            'setup' => fn () => ['operator' => $operator(), 'connection' => connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-c', 'name' => 'Sonarr C'])],
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->delete('/admin/connections/sonarr-c'),
            'expect' => fn (array $c) => [AuditAction::ConnectionDeleted, 'connection', (int) $c['connection']->id],
        ],
        'app-api.connections.test' => [
            'setup' => function () use ($operator) {
                Http::fake(['http://sonarr-draft.example.invalid:8989/*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.1'), 200)]);

                return ['operator' => $operator(), 'connection' => connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-d', 'name' => 'Sonarr D'])];
            },
            'call' => fn (array $c) => $app($c['operator'])->postJson('/api/v1/app/connections/sonarr-d/test'),
            'expect' => fn (array $c) => [AuditAction::ConnectionTested, 'connection', (int) $c['connection']->id],
        ],
        'app-api.connections.test_draft' => [
            'setup' => function () use ($operator) {
                Http::fake(['*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.1'), 200)]);

                return ['operator' => $operator()];
            },
            'call' => fn (array $c) => $app($c['operator'])->postJson('/api/v1/app/connections/test', ['kind' => 'sonarr', 'base_url' => 'http://sonarr-draft.example.invalid:8989', 'api_key' => 'typed-fixture-key']),
            'expect' => fn (array $c) => [AuditAction::ConnectionTested, null, null],
        ],
        'app-api.connections.test_all' => [
            'setup' => fn () => ['operator' => $operator(), 'connection' => connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-all', 'name' => 'Sonarr All'])],
            'call' => fn (array $c) => $app($c['operator'])->postJson('/api/v1/app/connections/test-all'),
            'expect' => fn (array $c) => [AuditAction::ConnectionsTestedAll, null, null],
        ],
        'app-api.connections.plex.poll' => [
            'setup' => function () use ($operator) {
                // plex.tv lists the address of the connection below for the server, as it must for a token to be taken.
                fakePlex()->connections = [['protocol' => 'https', 'address' => 'plex-e.example.invalid', 'port' => 32400, 'uri' => 'https://plex-e.example.invalid:32400', 'local' => false, 'relay' => false]];
                // Stubs of an earlier case would win over this one: start from a clean client.
                Http::swap(new Factory);
                Http::fake(['plex-e.example.invalid*' => Http::response(versionBody(ConnectionKind::Plex, '1.41.2'), 200)]);

                return ['operator' => $operator(), 'connection' => connectionOf(ConnectionKind::Plex, ['slug' => 'plex-e', 'name' => 'Plex E', 'api_key' => null, 'base_url' => 'https://plex-e.example.invalid:32400'])];
            },
            'call' => function (array $c) use ($app) {
                $api = $app($c['operator']);
                $pin = $api->postJson('/api/v1/app/connections/plex-e/plex/pin')->json('pin_id');
                fakePlex()->approve();

                return $api->postJson("/api/v1/app/connections/plex-e/plex/pin/{$pin}/poll");
            },
            'expect' => fn (array $c) => [AuditAction::ConnectionPlexLinked, 'connection', (int) $c['connection']->id],
        ],
        'media-shares.store' => [
            'setup' => fn () => ['operator' => $operator(), 'root' => mediaShareRoot()],
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->post('/media-shares', ['name' => 'Series', 'site_type' => 'central', 'root_path' => $c['root']]),
            'expect' => fn () => [AuditAction::MediaShareCreated, 'media_share', null],
        ],
        'media-shares.update' => [
            'setup' => fn () => ['operator' => $operator(), 'share' => MediaShare::query()->create(['name' => 'Renaming', 'site_type' => 'central', 'root_path' => '/srv/media/tv'])],
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->put("/media-shares/{$c['share']->id}", ['name' => 'TV']),
            'expect' => fn (array $c) => [AuditAction::MediaShareChanged, 'media_share', (int) $c['share']->id],
        ],
        'media-shares.destroy' => [
            'setup' => fn () => ['operator' => $operator(), 'share' => MediaShare::query()->create(['name' => 'Leaving', 'site_type' => 'central', 'root_path' => '/srv/media/tv'])],
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->delete("/media-shares/{$c['share']->id}"),
            'expect' => fn (array $c) => [AuditAction::MediaShareDeleted, 'media_share', (int) $c['share']->id],
        ],
        'settings.general.update' => [
            'setup' => fn () => ['operator' => $operator()],
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->put('/settings/general', generalForm()),
            'expect' => fn () => [AuditAction::SettingChanged, null, null],
        ],
        'app-api.tokens.store' => [
            'setup' => fn () => ['user' => $friend()],
            'call' => fn (array $c) => $app($c['user'])->postJson('/api/v1/app/tokens', ['name' => 'script', 'permissions' => ['catalog.browse'], 'expires' => '30']),
            'expect' => fn () => [AuditAction::TokenIssued, 'token', null],
        ],
        'app-api.tokens.destroy' => [
            'setup' => function () use ($friend) {
                $user = $friend();

                return ['user' => $user, 'token' => $user->createToken('old', ['catalog.browse'])->accessToken];
            },
            'call' => fn (array $c) => $app($c['user'])->deleteJson("/api/v1/app/tokens/{$c['token']->id}"),
            'expect' => $onToken(AuditAction::TokenRevoked),
        ],
        'app-api.invitations.store' => [
            'setup' => fn () => ['operator' => $operator()],
            'call' => fn (array $c) => $app($c['operator'])->postJson('/api/v1/app/invitations', ['days' => 7, 'note' => 'For Sam']),
            'expect' => $onInvitation(AuditAction::InvitationIssued),
        ],
        'app-api.invitations.destroy' => [
            'setup' => fn () => ['operator' => $operator(), 'invitation' => $invitation()],
            'call' => fn (array $c) => $app($c['operator'])->deleteJson("/api/v1/app/invitations/{$c['invitation']->id}"),
            'expect' => $onInvitation(AuditAction::InvitationRevoked),
        ],
        'api.invitations.store' => [
            // The token is made in the setup: the watcher of writes sees only what the request writes.
            'setup' => fn () => ['bearer' => $operator()->createToken('t', ['invitations.create'])->plainTextToken],
            'call' => fn (array $c) => test()->withToken($c['bearer'])->postJson('/api/v1/invitations', ['days' => 3]),
            'expect' => $onInvitation(AuditAction::InvitationIssued),
        ],
        'api.invitations.destroy' => [
            'setup' => fn () => ['bearer' => $operator()->createToken('t', ['invitations.revoke'])->plainTextToken, 'invitation' => $invitation()],
            'call' => fn (array $c) => test()->withToken($c['bearer'])->deleteJson("/api/v1/invitations/{$c['invitation']->id}"),
            'expect' => $onInvitation(AuditAction::InvitationRevoked),
        ],
        'account.identities.destroy' => [
            'setup' => function () use ($friend) {
                $user = $friend();
                $provider = oidcProvider('inventory');
                app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'inventory-sub'), AttachReason::Invited);

                return ['user' => $user, 'identity' => $user->identities()->sole()];
            },
            'call' => fn (array $c) => $confirmed($c['user'])->delete('/account/identities/'.$c['identity']->id),
            'expect' => $onUser(AuditAction::IdentityUnlinked),
        ],
        'account.pgp-key' => [
            'setup' => fn () => ['user' => $friend()],
            'call' => fn (array $c) => $confirmed($c['user'])->put('/account/pgp-key', ['pgp_public_key' => TestKeys::pair()[0]]),
            'expect' => $onUser(AuditAction::PgpKeySet),
        ],
        'account.pgp-key.destroy' => [
            'setup' => fn () => ['user' => $friend()],
            'call' => fn (array $c) => $confirmed($c['user'])->delete('/account/pgp-key'),
            'expect' => $onUser(AuditAction::PgpKeyRemoved),
        ],
        'account.pgp-key.hold.destroy' => [
            'setup' => function () use ($friend) {
                $user = $friend();
                $user->forceFill(['mail_held_at' => now()])->save();

                return ['user' => $user];
            },
            'call' => fn (array $c) => $confirmed($c['user'])->delete('/account/pgp-key/hold'),
            'expect' => $onUser(AuditAction::PgpHoldReleased),
        ],
        'account.switched-off.allow' => [
            'setup' => function () use ($friend) {
                $user = $friend();
                $user->forceFill(['password_disabled_at' => now()])->save();

                return ['user' => $user];
            },
            'call' => fn (array $c) => $confirmed($c['user'])->post('/account/switched-off/password'),
            'expect' => $onUser(AuditAction::SignInAllowed),
        ],
        'account.switched-off.destroy' => [
            'setup' => function () use ($friend) {
                $user = $friend();
                $user->forceFill(['password_disabled_at' => now()])->save();

                return ['user' => $user];
            },
            'call' => fn (array $c) => $confirmed($c['user'])->delete('/account/switched-off/password'),
            'expect' => $onUser(AuditAction::PasswordRemoved),
        ],
        'account.recovery-reviewed' => [
            'setup' => fn () => ['user' => $friend()],
            'call' => fn (array $c) => $confirmed($c['user'])->post('/account/recovery-reviewed'),
            'expect' => $onUser(AuditAction::RecoveryReviewed),
        ],
        'account.recovery.accept' => [
            'setup' => function () use ($friend) {
                $user = $friend();
                $provider = oidcProvider('inventory-accept');
                app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'inventory-accept-sub'), AttachReason::Invited);
                $user->forceFill(['recovery_review_at' => now(), 'recovery_pending' => ['way' => 'password', 'id' => null]])->save();

                return ['user' => $user];
            },
            'call' => fn (array $c) => $confirmed($c['user'])->post('/account/recovery/accept'),
            'expect' => $onUser(AuditAction::SignInsDisabled),
        ],
        'account.recovery.reject' => [
            // The noted way is another one than the session's: the door leaves the note to the holder.
            'setup' => function () use ($friend) {
                $user = $friend();
                $provider = oidcProvider('inventory-reject');
                app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'inventory-reject-sub'), AttachReason::Invited);
                $identity = $user->identities()->where('method', 'oidc')->sole();
                $user->forceFill(['recovery_review_at' => now(), 'recovery_pending' => ['way' => 'identity', 'id' => $identity->id]])->save();

                return ['user' => $user];
            },
            'call' => fn (array $c) => $confirmed($c['user'])->post('/account/recovery/reject'),
            'expect' => $onUser(AuditAction::RecoveryRejected),
        ],
        'settings.mail.smtp' => [
            'setup' => fn () => ['operator' => $operator()],
            'call' => fn (array $c) => $confirmed($c['operator'])->put('/settings/mail/smtp', ['host' => 'smtp.example.org', 'port' => 587, 'encryption' => 'starttls', 'from_address' => 'tesserarr@example.org']),
            'expect' => $onMail(AuditAction::MailSettingsChanged),
        ],
        'settings.mail.discover' => [
            'setup' => function () use ($operator) {
                fakeMailDns(['jmap.example.net' => ['93.184.216.30']]);
                Http::fake([
                    'https://jmap.example.net/jmap/session' => Http::response(Jmap::fixture('session-anonymous.json')),
                    'https://jmap.example.net/*' => Http::response('', 404),
                    'https://mail.example.org/jmap/' => Http::response('', 404),
                ]);

                return ['operator' => $operator()];
            },
            'call' => fn (array $c) => $confirmed($c['operator'])->post('/settings/mail/discover', ['from_address' => 'tesserarr@example.org', 'session_url' => 'https://jmap.example.net/jmap/session']),
            'expect' => $onMail(AuditAction::MailSignInStarted),
        ],
        'settings.mail.device' => [
            'setup' => function () use ($operator) {
                fakeMailDns();
                Http::fake([
                    'https://mail.example.org/auth/register' => Http::response(['client_id' => 'swc1.EXAMPLE'], 201),
                    'https://mail.example.org/auth/device' => Http::response(Jmap::fixture('device-authorization.json')),
                ]);
                pendingDiscovery();

                return ['operator' => $operator()];
            },
            'call' => fn (array $c) => $confirmed($c['operator'])->post('/settings/mail/device', ['discovery' => MAIL_DISCOVERY]),
            'expect' => $onMail(AuditAction::MailSignInStarted),
        ],
        'settings.mail.code' => [
            'setup' => function () use ($operator) {
                pendingDiscovery();

                return ['operator' => $operator()];
            },
            'call' => fn (array $c) => $confirmed($c['operator'])->post('/settings/mail/code', ['client_id' => 'tesserarr', 'discovery' => MAIL_DISCOVERY]),
            'expect' => $onMail(AuditAction::MailSignInStarted),
        ],
        'settings.mail.secret' => [
            'setup' => function () use ($operator) {
                fakeJmapServer([]);
                pendingDiscovery();

                return ['operator' => $operator()];
            },
            'call' => fn (array $c) => $confirmed($c['operator'])->post('/settings/mail/secret', ['method' => 'token', 'secret' => 'EXAMPLE_token', 'discovery' => MAIL_DISCOVERY]),
            'expect' => $onMail(AuditAction::MailConnected),
        ],
        'settings.mail.policy' => [
            'setup' => fn () => ['operator' => $operator()],
            'call' => fn (array $c) => $confirmed($c['operator'])->put('/settings/mail/policy', ['without_key' => 'withhold', 'allow_private_hosts' => false]),
            'expect' => fn () => [AuditAction::SettingChanged, null, null],
        ],
        'settings.mail.test' => [
            'setup' => function () {
                readySmtpAccount(closedPort());
                // The policy call above may have switched plain mail off (ADR-0030).
                app(Settings::class)->set(WithoutKeyPolicy::SETTING, WithoutKeyPolicy::SendPlain->value, Actor::cli('test'));

                return ['operator' => User::factory()->operator()->withConfirmedEmail()->create()];
            },
            'call' => fn (array $c) => $confirmed($c['operator'])->post('/settings/mail/test'),
            'expect' => $onMail(AuditAction::MailTested),
        ],
        'settings.mail.destroy' => [
            'setup' => function () use ($operator) {
                readySmtpAccount(25);

                return ['operator' => $operator()];
            },
            'call' => fn (array $c) => $confirmed($c['operator'])->delete('/settings/mail'),
            'expect' => $onMail(AuditAction::MailDisconnected),
        ],
        // Task 12: the second factors, the recovery codes, the switch for everybody, the operator's reset.
        'two-factor.enable' => [
            'setup' => fn () => ['user' => $friend()],
            'call' => fn (array $c) => $confirmed($c['user'])->postJson('/user/two-factor-authentication'),
            'expect' => $onUser(AuditAction::TotpSetupStarted),
        ],
        'two-factor.confirm' => [
            'setup' => function () use ($friend) {
                $user = $friend();
                $secret = (new Google2FA)->generateSecretKey();
                $stored = encrypt($secret);
                $user->forceFill(['two_factor_secret' => $stored])->save();

                return ['user' => $user, 'secret' => $secret, 'begun' => hash('sha256', $stored)];
            },
            'call' => fn (array $c) => test()->actingAs($c['user'], 'web')
                ->withSession([
                    EnableTwoFactorWithoutFortifyCodes::BEGUN => $c['begun'],
                    'confirmation.flows' => ['setup_totp' => confirmedFor($c['user'], SecurityAction::SetupTotp)['confirmation.proofs']['setup_totp']],
                ])
                ->postJson('/user/confirmed-two-factor-authentication', ['code' => (new Google2FA)->getCurrentOtp($c['secret'])]),
            'expect' => $onUser(AuditAction::TotpEnabled),
        ],
        'two-factor.disable' => [
            'setup' => fn () => ['user' => User::factory()->withRole(Roles::USER)->withTwoFactor()->create()],
            'call' => fn (array $c) => $confirmed($c['user'])->deleteJson('/user/two-factor-authentication'),
            'expect' => $onUser(AuditAction::TotpRemoved),
        ],
        'passkey.store' => [
            'setup' => fn () => ['user' => $friend()],
            'call' => function (array $c) {
                app(ConfirmationProofs::class)->issue(session()->driver(), $c['user'], SecurityAction::AddPasskey, ProofKind::Passkey);
                $options = test()->actingAs($c['user'], 'web')->getJson('/user/passkeys/options')->json('options');

                return test()->postJson('/user/passkeys', ['name' => 'Laptop', 'credential' => (new VirtualAuthenticator)->register($options)]);
            },
            'expect' => $onUser(AuditAction::PasskeyAdded),
        ],
        'passkey.destroy' => [
            'setup' => function () use ($friend) {
                $user = $friend();

                return ['user' => $user, 'passkey' => $user->passkeys()->forceCreate(['user_id' => $user->id, 'name' => 'Old', 'credential_id' => 'old-'.$user->id, 'credential' => []])];
            },
            'call' => fn (array $c) => $confirmed($c['user'])->deleteJson("/user/passkeys/{$c['passkey']->id}"),
            'expect' => $onUser(AuditAction::PasskeyRemoved),
        ],
        'passkey.rename' => [
            'setup' => function () use ($friend) {
                $user = $friend();

                return ['user' => $user, 'passkey' => $user->passkeys()->forceCreate(['user_id' => $user->id, 'name' => 'Old', 'credential_id' => 'old-'.$user->id, 'credential' => []])];
            },
            'call' => fn (array $c) => $confirmed($c['user'])->patch("/user/passkeys/{$c['passkey']->id}", ['name' => 'Phone']),
            'expect' => $onUser(AuditAction::PasskeyRenamed),
        ],
        'account.recovery-codes.regenerate' => [
            'setup' => fn () => ['user' => User::factory()->withRole(Roles::USER)->withTwoFactor()->create()],
            'call' => fn (array $c) => $confirmed($c['user'])->post('/account/recovery-codes'),
            'expect' => $onUser(AuditAction::RecoveryCodesGenerated),
        ],
        'mfa.challenge.recovery' => [
            'setup' => function () {
                $user = User::factory()->operator()->withTwoFactor()->create();

                return ['user' => $user, 'code' => app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp')[0]];
            },
            'call' => fn (array $c) => test()->signedInWithPasswordOnly($c['user'])->post('/mfa/challenge/recovery', ['recovery_code' => $c['code']]),
            'expect' => $onUser(AuditAction::RecoveryCodeUsed),
        ],
        'settings.oidc.store' => [
            'setup' => fn () => ['operator' => $operator()],
            'call' => fn (array $c) => $confirmed($c['operator'])->post('/settings/sign-in/oidc', oidcForm()),
            'expect' => fn () => [AuditAction::OidcProviderCreated, 'oidc_provider', null],
        ],
        'settings.oidc.update' => [
            'setup' => fn () => ['operator' => $operator(), 'provider' => oidcProvider('updated')],
            'call' => fn (array $c) => $confirmed($c['operator'])->put('/settings/sign-in/oidc/'.$c['provider']->id, oidcForm(['slug' => 'updated', 'display_name' => 'Renamed'])),
            'expect' => fn (array $c) => [AuditAction::OidcProviderChanged, 'oidc_provider', (int) $c['provider']->id],
        ],
        'settings.oidc.destroy' => [
            'setup' => fn () => ['operator' => $operator(), 'provider' => oidcProvider('removed')],
            'call' => fn (array $c) => $confirmed($c['operator'])->delete('/settings/sign-in/oidc/'.$c['provider']->id),
            'expect' => fn () => [AuditAction::OidcProviderDeleted, null, null],
        ],
        'settings.plex.update' => [
            'setup' => fn () => ['operator' => $operator()],
            'call' => fn (array $c) => $confirmed($c['operator'])->put('/settings/sign-in/plex', ['enabled' => true, 'mfa_trust' => 'require_own']),
            'expect' => fn () => [AuditAction::SettingChanged, null, null],
        ],
        'settings.header.update' => [
            'setup' => function () use ($operator) {
                // Switching on needs a shared secret in the environment.
                config(['tesserarr.header_auth.secret' => HEADER_TEST_SECRET]);

                return ['operator' => $operator()];
            },
            'call' => fn (array $c) => $confirmed($c['operator'])->put('/settings/sign-in/header', ['enabled' => true, 'mfa_trust' => 'require_own']),
            'expect' => fn () => [AuditAction::SettingChanged, null, null],
        ],
        'settings.oidc.logo.store' => [
            'setup' => fn () => ['operator' => $operator(), 'provider' => oidcProvider('logo')],
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')
                ->withHeaders(['Content-Type' => 'multipart/form-data; boundary=tesserarr', 'Content-Length' => '1024'])
                ->post('/settings/sign-in/oidc/'.$c['provider']->id.'/logo', ['logo' => oidcLogoUpload(oidcLogoBytes())]),
            'expect' => fn (array $c) => [AuditAction::OidcProviderChanged, 'oidc_provider', (int) $c['provider']->id],
        ],
        'settings.oidc.logo.destroy' => [
            'setup' => function () use ($operator) {
                $provider = oidcProvider('logo-off');
                app(OidcProviderLogos::class)->put($provider, oidcLogoBytes(), 'image/png');

                return ['operator' => $operator(), 'provider' => $provider];
            },
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->delete('/settings/sign-in/oidc/'.$c['provider']->id.'/logo'),
            'expect' => fn (array $c) => [AuditAction::OidcProviderChanged, 'oidc_provider', (int) $c['provider']->id],
        ],
        'settings.sign-in.update' => [
            'setup' => fn () => ['operator' => $operator()],
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->put('/settings/sign-in', ['mfa_everybody' => true]),
            'expect' => fn () => [AuditAction::SettingChanged, null, null],
        ],
        'app-api.users.factors.reset' => [
            'setup' => fn () => ['user' => User::factory()->withRole(Roles::USER)->withTwoFactor()->create(), 'operator' => $operator()],
            'call' => fn (array $c) => $app($c['operator'])->postJson("/api/v1/app/users/{$c['user']->id}/factors/reset", ['factor' => 'totp']),
            'expect' => $onUser(AuditAction::FactorReset),
        ],
        'app-api.media-shares.plex.store' => [
            'setup' => function () use ($operator) {
                Http::fake(['*' => Http::response(plexSections([plexLibrary('1', 'TV', 'show', ['/data/media/tv'])]), 200)]);

                return ['operator' => $operator(), 'connection' => connectionOf(ConnectionKind::Plex, ['slug' => 'plex-share', 'name' => 'Plex Share', 'base_url' => 'http://plex-share.example.invalid:32400']), 'root' => mediaShareRoot()];
            },
            'call' => fn (array $c) => $app($c['operator'])->postJson('/api/v1/app/media-shares/plex/plex-share/import', ['rows' => [['section_key' => '1', 'plex_path' => '/data/media/tv', 'local_path' => $c['root'], 'name' => 'From Plex', 'kind' => 'series']]]),
            'expect' => fn () => [AuditAction::MediaShareCreated, 'media_share', null],
        ],
        'app-api.media-shares.plex.prefixes.destroy' => [
            'setup' => function () use ($operator) {
                $connection = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-pair', 'name' => 'Plex Pair']);

                return ['operator' => $operator(), 'connection' => $connection, 'pair' => PlexImportPrefix::query()->create(['connection_id' => $connection->id, 'plex_prefix' => '/data', 'local_prefix' => '/srv'])];
            },
            'call' => fn (array $c) => $app($c['operator'])->deleteJson("/api/v1/app/media-shares/plex/plex-pair/prefixes/{$c['pair']->id}"),
            'expect' => fn (array $c) => [AuditAction::PlexImportPrefixRemoved, 'connection', (int) $c['connection']->id],
        ],
        'app-api.shares.grants.bulk' => [
            'setup' => fn () => ['operator' => $operator(), 'share' => indexedShare(['Serien'], 'Bulk')],
            'call' => fn (array $c) => $app($c['operator'])->postJson("/api/v1/app/shares/{$c['share']->id}/grants/bulk", ['paths' => ['Serien'], 'action' => 'grant', 'audience' => 'all']),
            'expect' => fn (array $c) => [AuditAction::GrantCreated, 'media_share', (int) $c['share']->id],
        ],
        'app-api.grants.destroy' => [
            'setup' => fn () => ['operator' => $operator(), 'grant' => grantOn(indexedShare(['Serien'], 'Unbulk'), null, 'Serien')],
            'call' => fn (array $c) => $app($c['operator'])->deleteJson("/api/v1/app/grants/{$c['grant']->id}"),
            'expect' => fn (array $c) => [AuditAction::GrantDeleted, 'media_share', (int) $c['grant']->media_share_id],
        ],
        'app-api.grants.reactivate' => [
            'setup' => function () use ($operator) {
                $share = indexedShare(['Serien'], 'Reactivated');
                $grant = grantOn($share, null, 'Serien');
                $grant->forceFill(['orphaned_at' => now()])->save();

                return ['operator' => $operator(), 'grant' => $grant];
            },
            'call' => fn (array $c) => $app($c['operator'])->postJson("/api/v1/app/grants/{$c['grant']->id}/reactivate"),
            'expect' => fn (array $c) => [AuditAction::GrantReactivated, 'media_share', (int) $c['grant']->media_share_id],
        ],
        'app-api.shares.rescan' => [
            'setup' => fn () => ['operator' => $operator(), 'share' => indexShare(indexTree(['Serien' => ['a.mkv' => 'x']]), 'Rescanned')],
            'call' => fn (array $c) => $app($c['operator'])->postJson("/api/v1/app/shares/{$c['share']->id}/rescan", ['path' => '']),
            'expect' => fn (array $c) => [AuditAction::MediaShareReindexed, 'media_share', (int) $c['share']->id],
        ],
        'app-api.satellites.store' => [
            'setup' => fn () => ['operator' => $operator()],
            'call' => fn (array $c) => $app($c['operator'])->postJson('/api/v1/app/satellites', ['name' => 'Old NAS']),
            'expect' => fn () => [AuditAction::SatelliteRegistered, 'satellite', null],
        ],
        'app-api.satellites.probe' => [
            'setup' => fn () => ['operator' => $operator(), 'satellite' => Satellite::query()->create(['name' => 'Probed NAS', 'capabilities' => ['probe']])],
            'call' => fn (array $c) => $app($c['operator'])->postJson("/api/v1/app/satellites/{$c['satellite']->id}/probe"),
            'expect' => fn (array $c) => [AuditAction::SatelliteProbeSent, 'satellite', (int) $c['satellite']->id],
        ],
        'app-api.satellites.destroy' => [
            'setup' => fn () => ['operator' => $operator(), 'satellite' => Satellite::query()->create(['name' => 'Revoked NAS'])],
            'call' => fn (array $c) => $app($c['operator'])->deleteJson("/api/v1/app/satellites/{$c['satellite']->id}"),
            'expect' => fn (array $c) => [AuditAction::SatelliteRevoked, 'satellite', (int) $c['satellite']->id],
        ],
        'api.satellite.jobs.result' => [
            'setup' => function () {
                $satellite = Satellite::query()->create(['name' => 'Working NAS', 'capabilities' => ['probe']]);
                $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);
                app(SatelliteJobs::class)->claim($satellite);

                return ['job' => $job, 'token' => $satellite->createToken('satellite', ['satellite.execute'])->plainTextToken];
            },
            'call' => fn (array $c) => test()->withToken($c['token'])->postJson("/api/v1/satellite/jobs/{$c['job']->id}/result", ['status' => 'done', 'result' => ['ok' => true]]),
            'expect' => fn (array $c) => [AuditAction::SatelliteJobFinished, 'satellite_job', (int) $c['job']->id],
        ],
        'app-api.admin.tokens.destroy' => [
            'setup' => fn () => ['token' => $friend()->createToken('old', ['catalog.browse'])->accessToken, 'operator' => $operator()],
            'call' => fn (array $c) => $app($c['operator'])->deleteJson("/api/v1/app/admin/tokens/{$c['token']->id}"),
            'expect' => $onToken(AuditAction::TokenRevoked),
        ],
    ];
}

/** @return list<Route> */
function allRoutes(): array
{
    return array_values(RouteFacade::getRoutes()->getRoutes());
}

/**
 * The auth groups a route must carry, from its uri alone: /api/v1/app/* is the session path, every other /api/v1/* the
 * token path, everything else (including api/V1 and api/v2, which are no token path) the web.
 *
 * @return list<string>
 */
function expectedAuthGroups(string $uri): array
{
    return match (true) {
        in_array($uri, Tests\Support\UNGROUPED_ROUTES, true) => [],
        str_starts_with($uri, 'api/v1/app/') || $uri === 'api/v1/app' => ['session-api'],
        str_starts_with($uri, 'api/v1/') || $uri === 'api/v1' => ['token-api'],
        default => ['web'],
    };
}

/** @return list<string> one line for each route whose auth groups are not the ones its uri calls for */
function routesInWrongAuthGroup(): array
{
    $wrong = [];

    foreach (allRoutes() as $route) {
        $groups = authGroupsOf($route);
        $expected = expectedAuthGroups($route->uri());

        if ($groups !== $expected) {
            $wrong[] = sprintf('%s %s: [%s], expected [%s]', implode('|', $route->methods()), $route->uri(), implode(', ', $groups), implode(', ', $expected));
        }
    }

    return $wrong;
}

it('assigns every route to exactly one auth group', function () {
    expect(routesInWrongAuthGroup())->toBe([]);
});

// A token-api route outside /api/v1/ is neither exported (the API document lists /api/v1 only) nor reached by the quality
// gate of the API, so it would be an undocumented token path. The inventory is what turns it red (#136 L2).
it('fails the inventory for a token-api route outside /api/v1/', function (string $uri) {
    expect(routesInWrongAuthGroup())->toBe([]);

    RouteFacade::middleware('token-api')->get($uri, fn () => 'open');
    RouteFacade::getRoutes()->refreshNameLookups();

    expect(routesInWrongAuthGroup())->toBe([sprintf('GET|HEAD %s: [token-api], expected [web]', $uri)]);
})->with(['api/V1/_probe', 'api/v2/_probe', 'api/v10/_probe', 'api/v1x/_probe', 'api/_probe', 'api/V1/app/_probe']);

it('accepts a token-api route under /api/v1/ and a session-api route under /api/v1/app/', function () {
    RouteFacade::middleware('token-api')->get('api/v1/_probe', fn () => 'open');
    RouteFacade::middleware('session-api')->get('api/v1/app/_probe', fn () => 'open');
    RouteFacade::getRoutes()->refreshNameLookups();

    expect(routesInWrongAuthGroup())->toBe([]);
});

it('fails the inventory for a route without a group, naming its uri', function () {
    RouteFacade::get('/_no-group', fn () => 'open');
    RouteFacade::middleware('web')->prefix('api/v1')->get('_web-on-token-path', fn () => 'open');
    RouteFacade::getRoutes()->refreshNameLookups();

    $byUri = collect(allRoutes())->keyBy(fn (Route $r) => $r->uri());

    expect(authGroupsOf($byUri['_no-group']))->toBe([])
        ->and(authGroupsOf($byUri['api/v1/_web-on-token-path']))->toBe(['web']);
});

it('marks every mutating route as audited or names why it is not', function () {
    $unmarked = [];

    foreach (allRoutes() as $route) {
        if (! isMutating($route)) {
            continue;
        }

        $audited = ($route->defaults['audited'] ?? false) === true;
        $reason = unauditedReason($route);

        if ($audited === ($reason !== null)) {
            $unmarked[] = sprintf('%s %s: %s', implode('|', $route->methods()), $route->uri(), $audited ? 'audited and exempt' : 'neither audited nor exempt');
        }
    }

    expect($unmarked)->toBe([]);
});

it('writes an audit entry for every mutating route', function () {
    Mail::fake();
    $calls = auditedRouteCalls();
    $audited = array_values(array_filter(allRoutes(), fn (Route $r) => ($r->defaults['audited'] ?? false) === true));

    expect(array_map(fn (Route $r) => (string) $r->getName(), $audited))->toEqualCanonicalizing(array_keys($calls));

    foreach ($audited as $route) {
        $name = (string) $route->getName();
        $context = $calls[$name]['setup']();
        // Counted after the setup: what it logged is no proof of the action.
        $before = (int) (AuditEntry::query()->max('id') ?? 0);

        $response = $calls[$name]['call']($context);
        [$action, $subjectType, $subjectId] = $calls[$name]['expect']($context);

        $entry = AuditEntry::query()
            ->where('id', '>', $before)
            ->where('action', $action->value)
            ->where('outcome', AuditOutcome::Done)
            ->when($subjectType !== null, fn ($q) => $q->where('subject_type', $subjectType))
            ->when($subjectId !== null, fn ($q) => $q->where('subject_id', $subjectId));

        expect($response->status())->toBeLessThan(400, $name.' answered '.$response->status())
            ->and($entry->exists())->toBeTrue(sprintf('%s wrote no %s entry on %s %s', $name, $action->value, $subjectType ?? 'any subject', $subjectId ?? ''));

        auth()->forgetGuards();
        $this->flushSession();
        $this->flushHeaders();
    }
});

/**
 * The calls of routes that write no audit entry (so auditedRouteCalls() has
 * none) but check the actor, or that write on GET.
 *
 * @return array<string, array{setup: Closure(): array<string, mixed>, call: Closure(array<string, mixed>): TestResponse}>
 */
function otherActorCheckedCalls(): array
{
    $satellite = function (): array {
        $satellite = Satellite::query()->create(['name' => 'Claiming NAS '.bin2hex(random_bytes(4)), 'capabilities' => ['probe', 'index_scan']]);

        return ['satellite' => $satellite, 'token' => $satellite->createToken('satellite', ['satellite.execute'])->plainTextToken];
    };

    return [
        'api.satellite.jobs.claim' => [
            'setup' => function () use ($satellite) {
                $context = $satellite();
                app(SatelliteJobs::class)->enqueue($context['satellite'], JobType::Probe, []);

                return $context;
            },
            'call' => fn (array $c) => test()->withToken($c['token'])->postJson('/api/v1/satellite/jobs/claim'),
        ],
        'api.satellite.jobs.index_batch' => [
            'setup' => function () use ($satellite) {
                $context = $satellite();
                $share = MediaShare::query()->create(['name' => 'Remote '.bin2hex(random_bytes(4)), 'site_type' => 'satellite', 'satellite_id' => $context['satellite']->id, 'root_name' => 'media']);
                $job = app(SatelliteJobs::class)->enqueue($context['satellite'], JobType::IndexScan, ['share_id' => $share->id, 'root' => 'media', 'path' => '', 'mode' => 'full']);
                app(SatelliteJobs::class)->claim($context['satellite']);

                return $context + ['job' => $job];
            },
            'call' => fn (array $c) => test()->withToken($c['token'])->postJson("/api/v1/satellite/jobs/{$c['job']->id}/index-batch", [
                'batch_no' => 1, 'final' => false, 'entries' => [['path' => 'a', 'entry_count' => 1, 'child_folder_count' => 0, 'size_bytes' => 1, 'mtime' => 1]],
            ]),
        ],
        'settings.mail.device.poll' => [
            'setup' => function () {
                fakeMailDns();
                Http::fake([
                    'https://mail.example.org/auth/register' => Http::response(['client_id' => 'swc1.EXAMPLE'], 201),
                    'https://mail.example.org/auth/device' => Http::response(Jmap::fixture('device-authorization.json')),
                    'https://mail.example.org/auth/token' => Http::response(['error' => 'authorization_pending'], 400),
                ]);
                pendingDiscovery();
                $operator = User::factory()->operator()->create();
                test()->actingAs($operator, 'web')->withSession(confirmedFor($operator, ...SecurityAction::cases()))->post('/settings/mail/device', ['discovery' => MAIL_DISCOVERY]);

                return ['operator' => $operator];
            },
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->post('/settings/mail/device/poll'),
        ],
        'app-api.connections.folders' => [
            'setup' => function () {
                $satellite = Satellite::query()->create(['name' => 'Folder NAS '.bin2hex(random_bytes(4)), 'capabilities' => ['syncthing_folders']]);
                $slug = 'st-'.bin2hex(random_bytes(4));
                connectionOf(ConnectionKind::Syncthing, ['slug' => $slug, 'name' => $slug, 'via_satellite_id' => $satellite->id, 'api_key' => null, 'base_url' => 'http://127.0.0.1:8384']);

                return ['operator' => User::factory()->operator()->create(), 'slug' => $slug];
            },
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->withHeader('X-Requested-With', 'tesserarr')->getJson("/api/v1/app/connections/{$c['slug']}/folders"),
        ],
        'settings.mail.callback' => [
            'setup' => function () {
                fakeJmapServer([], ['https://mail.example.org/auth/token' => Http::response(['access_token' => 'EXAMPLE_access', 'token_type' => 'Bearer', 'expires_in' => 3600, 'refresh_token' => 'EXAMPLE_refresh'])]);
                pendingDiscovery();
                $operator = User::factory()->operator()->create();
                $url = test()->actingAs($operator, 'web')->withSession(confirmedFor($operator, ...SecurityAction::cases()))
                    ->post('/settings/mail/code', ['client_id' => 'tesserarr', 'discovery' => MAIL_DISCOVERY])->headers->get('Location')
                    ?? throw new RuntimeException('no sign-in address');
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                return ['operator' => $operator, 'query' => http_build_query(['code' => 'EXAMPLE_code', 'state' => $query['state'] ?? '', 'iss' => authorizationServerFixture()->issuer])];
            },
            'call' => fn (array $c) => test()->actingAs($c['operator'], 'web')->get('/'.MailSettingsController::CALLBACK.'?'.$c['query']),
        ],
    ];
}

/** Ends what signs the current request, as a lock or recovery that lands now would. */
function takeTheSignInBack(): bool
{
    $actor = request()->user();
    if ($actor instanceof User && $actor->currentAccessToken() instanceof PersonalAccessToken) {
        $actor->tokens()->delete();
    } elseif ($actor instanceof User) {
        SignInEpoch::raise(User::query()->findOrFail($actor->id));
    } elseif ($actor instanceof Satellite) {
        $actor->tokens()->delete();
    } else {
        return false;
    }

    return true;
}

/**
 * From the route registration: every route that writes, without the exempt ones.
 * A route that is new here has no call yet and fails.
 *
 * @return list<string>
 */
function actorCheckedRouteNames(): array
{
    $names = [];
    foreach (allRoutes() as $route) {
        $name = (string) ($route->getName() ?? $route->uri());
        if ((isMutating($route) || in_array($name, Tests\Support\WRITING_GET_ROUTES, true)) && ! array_key_exists($name, Tests\Support\ACTOR_CHECK_EXEMPT)) {
            $names[] = $name;
        }
    }

    return $names;
}

it('writes nothing for a sign-in that ends while the request runs', function () {
    Mail::fake();
    $calls = auditedRouteCalls() + otherActorCheckedCalls();

    // The first transaction of the request with a signed-in actor: after every check at its start.
    $armed = false;
    $taken = false;
    Event::listen(TransactionBeginning::class, function () use (&$armed, &$taken): void {
        if ($armed && takeTheSignInBack()) {
            $armed = false;
            $taken = true;
        }
    });

    $failures = [];
    foreach (actorCheckedRouteNames() as $name) {
        if (! isset($calls[$name])) {
            $failures[$name] = 'no call: add one, or a reason to ACTOR_CHECK_EXEMPT';

            continue;
        }
        $context = $calls[$name]['setup']();
        $before = (int) (AuditEntry::query()->max('id') ?? 0);

        [$armed, $taken] = [true, false];
        $response = $calls[$name]['call']($context);
        $armed = false;

        $logged = AuditEntry::query()->where('id', '>', $before)->where('outcome', AuditOutcome::Done)->pluck('action')
            ->map(fn (mixed $action) => $action instanceof AuditAction ? $action->value : (string) $action)->implode(', ');
        $refused = $response->isRedirect(route('login')) || $response->status() === 401;
        if (! $taken || ! $refused || $logged !== '') {
            $failures[$name] = sprintf('%s; status %d; logged [%s]', $taken ? 'taken' : 'no transaction', $response->status(), $logged);
        }

        auth()->forgetGuards();
        $this->flushSession();
        $this->flushHeaders();
    }

    expect($failures)->toBe([]);
});

/** Writes that may stand outside the lock of the actor: table statement => why. */
const WRITES_OUTSIDE_THE_LOCK = [
    '/^insert into "audit_entries"/' => 'logged after the commit of the change it names',
    '/^update "connections" set "last_status"/' => 'the outcome of a probe',
    '/^update "personal_access_tokens" set "last_used_at"/' => 'Sanctum notes the use of a token',
];

/**
 * Watches every statement of a call: an INSERT, UPDATE or DELETE has to stand in a transaction of the request (one
 * level above the test's own) in which a row of `users` or `satellites` was locked before. Ending the sign-in at the
 * first transaction alone would not see a guard in one transaction and the write in another (ADR-0035).
 *
 * @return Closure(Closure(): mixed): list<string> runs the call and returns the statements that were not guarded
 */
function writeWatcher(): Closure
{
    $state = new stdClass;
    [$state->armed, $state->locked, $state->found, $state->outer] = [false, false, [], DB::transactionLevel()];

    Event::listen(TransactionBeginning::class, function () use ($state): void {
        if ($state->armed && DB::transactionLevel() === $state->outer + 1) {
            $state->locked = false;
        }
    });
    DB::listen(function (QueryExecuted $query) use ($state): void {
        if (! $state->armed) {
            return;
        }
        if (preg_match('/from "(users|satellites)" .*for (update|share|no key update)/', $query->sql) === 1) {
            $state->locked = true;
        } elseif (preg_match('/^\s*(insert into|update|delete from)\s/i', $query->sql) === 1
            && (DB::transactionLevel() <= $state->outer || ! $state->locked)
            && array_filter(array_keys(WRITES_OUTSIDE_THE_LOCK), fn (string $pattern) => preg_match($pattern, $query->sql) === 1) === []) {
            $state->found[] = Str::limit($query->sql, 80);
        }
    });

    return function (Closure $call) use ($state): array {
        [$state->armed, $state->locked, $state->found] = [true, false, []];
        $call();
        $state->armed = false;

        return $state->found;
    };
}

it('writes only behind the lock of the actor, in the same transaction', function () {
    Mail::fake();
    $calls = auditedRouteCalls() + otherActorCheckedCalls();
    $watch = writeWatcher();

    $unguarded = [];
    foreach (actorCheckedRouteNames() as $name) {
        if (! isset($calls[$name])) {
            continue;
        }
        $context = $calls[$name]['setup']();
        $found = $watch(fn () => $calls[$name]['call']($context));
        if ($found !== []) {
            $unguarded[$name] = array_values(array_unique($found));
        }

        auth()->forgetGuards();
        $this->flushSession();
        $this->flushHeaders();
    }

    expect($unguarded)->toBe([]);
});

it('sees a write that slips past the lock of the actor', function (string $way, bool $seen) {
    $user = User::factory()->create();
    $this->actingAs($user);
    $watch = writeWatcher();
    $guard = fn () => DB::transaction(fn () => LiveSession::lockActor());
    $change = fn () => DB::table('users')->where('id', $user->id)->update(['display_name' => 'Changed']);

    $found = $watch(function () use ($way, $guard, $change): void {
        match ($way) {
            'guarded' => LiveSession::write($change),
            'write after' => [$guard(), DB::transaction($change)],
            'write before' => [DB::transaction($change), $guard()],
            'write outside' => [$change(), LiveSession::write(fn () => null)],
        };
    });

    expect($found !== [])->toBe($seen);
})->with([
    'guarded' => ['guarded', false],
    'the guard in one transaction, the write in the next' => ['write after', true],
    'a write in a transaction before the guard' => ['write before', true],
    'a write outside a transaction before the guarded one' => ['write outside', true],
]);

it('exempts only routes that exist from the check of the actor', function () {
    $names = array_map(fn (Route $route) => (string) ($route->getName() ?? $route->uri()), allRoutes());

    expect(array_values(array_diff(array_keys(Tests\Support\ACTOR_CHECK_EXEMPT), $names)))->toBe([]);
});

it('gives exactly the listed routes a body limit other than 64 KiB', function () {
    $other = [];
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'limit.body:')) {
                $bytes = (int) explode(',', substr($middleware, strlen('limit.body:')))[0];
                if ($bytes !== LimitRequestBody::DEFAULT_LIMIT) {
                    $other[(string) $route->getName()] = $bytes;
                }
            }
        }
    }
    ksort($other);

    $listed = Tests\Support\BODY_LIMIT_EXCEPTIONS;
    ksort($listed);

    expect($other)->toBe($listed);
});
