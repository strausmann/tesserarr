<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Mfa\LiveSession;
use App\Models\User;
use App\Settings\SettingKey;
use App\Settings\Settings;
use App\Settings\SettingsRegistry;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use SensitiveParameter;
use Strausmann\JmapClient\Auth\AuthorizationCodeFlow;
use Strausmann\JmapClient\Auth\AuthorizationRequest;
use Strausmann\JmapClient\Auth\AuthorizationServer;
use Strausmann\JmapClient\Auth\ClientRegistrar;
use Strausmann\JmapClient\Auth\DeviceAuthorization;
use Strausmann\JmapClient\Auth\DeviceFlow;
use Strausmann\JmapClient\Auth\MetadataClient;
use Strausmann\JmapClient\Auth\TokenSet;
use Strausmann\JmapClient\Discovery\SessionLocator;
use Strausmann\JmapClient\Exceptions\JmapException;
use Strausmann\JmapClient\Exceptions\OAuthFailed;
use Throwable;

/**
 * The mail settings (task 10a, Settings-SignIn.dc.html): the one sending
 * account, set up in steps.
 *
 * - SMTP: host, port, encryption, user name and password, sender.
 * - JMAP: the sender's address finds the server (SessionLocator); then a
 *   sign-in with the mail account (device code, the primary way; the
 *   authorization code with PKCE for a client the mail server's
 *   administrator registered), or a token or an app password.
 * - A test mail to the operator's own confirmed address.
 *
 * Every step is logged with what changed, never a value. A sign-in in
 * progress is kept encrypted in mail_accounts.oauth_pending; it replaces
 * the working account only when it completed, so an operator who starts a
 * new sign-in does not stop the mail that goes out now.
 */
final class MailSetup
{
    /** Setting: discovery and sending may reach hosts in private networks. */
    public const ALLOW_PRIVATE_HOSTS = 'mail.allow_private_hosts';

    public const CLIENT_NAME = 'Tesserarr';

    /**
     * Reasons of a registration the mail server refused (issue 215): the page
     * answers them at the field for a client id the server's administrator
     * made, and leaves the other ways of signing in open.
     */
    public const REGISTRATION_REFUSED = ['registration_rejected', 'registration_unavailable', 'registration_not_supported', 'invalid_client_metadata', 'invalid_redirect_uri'];

    /**
     * What the test mail names beyond "it failed": a mail that may have gone out, a draft that stays, a key that could
     * not be checked just now.
     */
    private const DELIVERY_OUTCOMES = ['submission_unknown', 'draft_not_removed', 'key_check', 'smtp_timeout', 'smtp_answer_too_large'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Settings $settings,
        private readonly SettingsRegistry $registry,
        private readonly SessionLocator $locator,
        private readonly MetadataClient $metadata,
        private readonly ClientRegistrar $registrar,
        private readonly DeviceFlow $device,
        private readonly AuthorizationCodeFlow $code,
        private readonly Transport\AccountTransport $transport,
        private readonly MailAccountTokenStore $tokens,
    ) {}

    /**
     * Writes of the account (its server, client and tokens) take the lock of
     * the token refresh: a refresh in a worker never saves the tokens of the
     * old grant over a new sign-in, and finds a replaced account changed
     * (MailAccountTokenStore::forGrant) instead of using the new tokens.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function locked(callable $write): mixed
    {
        return $this->tokens->lock('1', function () use ($write) {
            // Under the lock of the account, the actor: no sign-in that ended stores a server or a secret.
            LiveSession::lockActor();

            return $write();
        });
    }

    /**
     * SMTP. An empty password keeps the stored one, for the same server, port and user name over an
     * encryption that is not weaker; anything else needs the password again, so a stored one is never
     * sent somewhere it was not given for.
     *
     * @param  array{host: string, port: int, encryption: string, username: ?string, password: ?string, from_address: string, from_name: ?string}  $input
     *
     * @throws MailSetupFailed
     */
    public function saveSmtp(#[SensitiveParameter] array $input, Actor $by): void
    {
        try {
            [$account, $changed] = $this->locked(fn () => $this->writeSmtp($input, $by));
        } catch (MailSetupFailed $failed) {
            $this->audit->record(AuditAction::MailSettingsChanged, $by, MailAccount::current(), ['transport' => MailAccount::SMTP, 'reason' => 'kept_secret_for_other_target'], AuditOutcome::Denied);

            throw $failed;
        }

        $this->audit->record(AuditAction::MailSettingsChanged, $by, $account, ['transport' => MailAccount::SMTP, 'fields' => self::fieldNames($changed)]);
    }

    /**
     * @param  array{host: string, port: int, encryption: string, username: ?string, password: ?string, from_address: string, from_name: ?string}  $input
     * @return array{MailAccount, list<string>}
     */
    private function writeSmtp(#[SensitiveParameter] array $input, Actor $by): array
    {
        $account = MailAccount::current();
        $password = $input['password'] ?? null;
        $kept = ($password === null || $password === '') && ($input['username'] ?? '') !== '' && $account->smtp_password !== null;
        if ($kept && ! self::sameSmtpTarget($account, $input)) {
            throw new MailSetupFailed('password_required');
        }
        $account->forceFill([
            'transport' => MailAccount::SMTP,
            'state' => MailAccount::READY,
            'from_address' => $input['from_address'],
            'from_name' => $input['from_name'] ?? null,
            'smtp_host' => $input['host'],
            'smtp_port' => $input['port'],
            'smtp_encryption' => $input['encryption'],
            'smtp_username' => ($input['username'] ?? '') === '' ? null : $input['username'],
            'smtp_password' => $password !== null && $password !== '' ? $password : (($input['username'] ?? '') === '' ? null : $account->smtp_password),
            'jmap_session_url' => null, 'jmap_auth' => null, 'jmap_username' => null, 'jmap_secret' => null,
            'oauth_issuer' => null, 'oauth_metadata' => null, 'oauth_client_id' => null,
            'oauth_access_token' => null, 'oauth_refresh_token' => null, 'oauth_expires_at' => null, 'oauth_pending' => null,
            'updated_by' => $by->type === Actor::USER ? $by->id : null,
        ]);
        $changed = array_keys($account->getDirty());
        $account->save();

        return [$account, $changed];
    }

    /**
     * Whether the stored password would go where it went before.
     *
     * @param  array{host: string, port: int, encryption: string, username: ?string}  $input
     */
    private static function sameSmtpTarget(MailAccount $account, array $input): bool
    {
        $strength = ['auto' => 0, 'starttls' => 1, 'tls' => 2];

        return strtolower((string) $account->smtp_host) === strtolower($input['host'])
            && (int) $account->smtp_port === $input['port']
            && $account->smtp_username === $input['username']
            && ($strength[$input['encryption']] ?? -1) >= ($strength[(string) $account->smtp_encryption] ?? PHP_INT_MAX);
    }

    /**
     * Finds the JMAP session for the sender's address (or a typed session
     * URL) and which sign-in methods it offers.
     *
     * @return array{session_url: string, source: string, methods: list<string>, issuer: ?string}
     *
     * @throws MailSetupFailed
     */
    public function discover(#[SensitiveParameter] string $address, ?string $fromName, ?string $sessionUrl, Actor $by): array
    {
        try {
            $found = $sessionUrl !== null && $sessionUrl !== '' ? $this->locator->fromUrl($sessionUrl) : $this->locator->locate($address);
        } catch (JmapException $failed) {
            $this->audit->record(AuditAction::MailSignInStarted, $by, null, ['step' => 'discover', 'reason' => $failed->reason], AuditOutcome::Denied);

            throw new MailSetupFailed($failed->reason);
        }

        $server = null;
        try {
            $server = $this->metadata->authorizationServer($this->metadata->issuerFor($found));
        } catch (JmapException) {
            // No OAuth: the token and the app password remain.
        }

        $methods = [];
        if ($server?->supportsDeviceFlow()) {
            $methods[] = 'device';
        }
        if ($server?->supportsAuthorizationCode()) {
            $methods[] = 'code';
        }
        $methods = [...$methods, 'token', 'password'];

        $account = MailAccount::current();
        $this->keepPending($account, [
            'step' => 'discovered',
            // What the page showed: a secret or a sign-in is sent back with it (pendingDiscovery).
            'discovery' => Str::random(32),
            'address' => $address,
            'name' => $fromName,
            'session_url' => $found->sessionUrl,
            'source' => $found->source,
            'metadata' => $server?->toArray(),
            'methods' => $methods,
        ]);

        $this->audit->record(AuditAction::MailSignInStarted, $by, $account, ['step' => 'discover', 'source' => $found->source, 'methods' => $methods]);

        return ['session_url' => $found->sessionUrl, 'source' => $found->source, 'methods' => $methods, 'issuer' => $server?->issuer];
    }

    /**
     * Starts the device sign-in: registers a public client when the server
     * allows it (or uses the client id the operator typed) and asks for a
     * user code.
     *
     * @return array{user_code: string, verification_uri: string, verification_uri_complete: ?string, expires_at: string, interval: int}
     *
     * @throws MailSetupFailed
     */
    public function startDeviceSignIn(?string $clientId, ?string $discovery, Actor $by): array
    {
        [$account, $pending, $server] = $this->pendingDiscovery($discovery);
        try {
            $clientId = $clientId !== null && $clientId !== '' ? $clientId : $this->register($server);
            $device = $this->device->start($server, $clientId);
        } catch (JmapException $failed) {
            $this->audit->record(AuditAction::MailSignInStarted, $by, $account, ['step' => 'device', 'reason' => $failed->reason], AuditOutcome::Denied);

            throw new MailSetupFailed($failed->reason);
        }

        $this->keepPending($account, [...$pending, 'step' => 'device', 'client_id' => $clientId, 'device' => $device->toArray()]);
        $this->audit->record(AuditAction::MailSignInStarted, $by, $account, ['step' => 'device']);

        return self::deviceView($device);
    }

    /**
     * Registers the client. Whatever the server answers that is a refusal comes out as one of
     * REGISTRATION_REFUSED, so that the page can answer it with a next step; a failure of the
     * connection stays what it is.
     *
     * @throws JmapException
     */
    private function register(AuthorizationServer $server): string
    {
        try {
            return $this->registrar->register($server, self::CLIENT_NAME);
        } catch (OAuthFailed $failed) {
            throw in_array($failed->reason, self::REGISTRATION_REFUSED, true) ? $failed : new OAuthFailed('registration_rejected', 'the registration');
        }
    }

    /**
     * Asks once whether the device sign-in was confirmed; never before the
     * interval the server set (DeviceFlow::poll).
     *
     * @return array{done: bool, user_code?: string, verification_uri?: string, verification_uri_complete?: ?string, expires_at?: string, interval?: int}
     *
     * @throws MailSetupFailed
     */
    public function pollDeviceSignIn(Actor $by): array
    {
        $account = MailAccount::current();
        $pending = $this->pending($account);
        if (($pending['step'] ?? null) !== 'device' || ! is_array($pending['device'] ?? null) || ! is_array($pending['metadata'] ?? null)) {
            throw new MailSetupFailed('no_signin_in_progress');
        }
        try {
            $server = AuthorizationServer::fromArray($pending['metadata']);
            $device = DeviceAuthorization::fromArray($pending['device']);
            $poll = $this->device->poll($server, (string) $pending['client_id'], $device);
        } catch (JmapException $failed) {
            // Another tab polled the same code and completed the sign-in:
            // the server refuses the second use, which is no failure here.
            if ($this->deviceSignInEnded($pending)) {
                return ['done' => true];
            }
            $this->keepPending($account, null);
            $this->audit->record(AuditAction::MailConnected, $by, $account, ['method' => 'device', 'reason' => $failed->reason], AuditOutcome::Denied);

            throw new MailSetupFailed($failed->reason);
        }

        if ($poll->tokens === null) {
            if ($this->deviceSignInEnded($pending)) {
                return ['done' => true];
            }
            $this->keepPending($account, [...$pending, 'device' => $poll->authorization->toArray()]);

            return ['done' => false, ...self::deviceView($poll->authorization)];
        }

        $this->connectOAuth($account, $pending, $server, $poll->tokens, 'device', $by);

        return ['done' => true];
    }

    /**
     * Starts the authorization code sign-in for a client the mail server's
     * administrator registered with the redirect $redirectUri.
     *
     * @throws MailSetupFailed
     */
    public function startCodeSignIn(string $clientId, string $redirectUri, ?string $discovery, Actor $by): string
    {
        [$account, $pending, $server] = $this->pendingDiscovery($discovery);
        try {
            $request = $this->code->begin($server, $clientId, $redirectUri);
        } catch (JmapException $failed) {
            throw new MailSetupFailed($failed->reason);
        }

        $this->keepPending($account, [...$pending, 'step' => 'code', 'client_id' => $clientId, 'request' => $request->toArray()]);
        $this->audit->record(AuditAction::MailSignInStarted, $by, $account, ['step' => 'code']);

        return $request->url;
    }

    /**
     * The redirect back from the mail server.
     *
     * @param  array<string, mixed>  $query
     *
     * @throws MailSetupFailed
     */
    public function completeCodeSignIn(array $query, Actor $by): void
    {
        $account = MailAccount::current();
        $pending = $this->pending($account);
        if (($pending['step'] ?? null) !== 'code' || ! is_array($pending['request'] ?? null) || ! is_array($pending['metadata'] ?? null)) {
            throw new MailSetupFailed('no_signin_in_progress');
        }
        try {
            $server = AuthorizationServer::fromArray($pending['metadata']);
            $tokens = $this->code->complete($server, (string) $pending['client_id'], AuthorizationRequest::fromArray($pending['request']), $query);
        } catch (JmapException $failed) {
            // A redirect with another state is not the answer to this sign-in: it must not end it.
            if ($failed->reason !== 'state_mismatch') {
                $this->keepPending($account, null);
            }
            $this->audit->record(AuditAction::MailConnected, $by, $account, ['method' => 'code', 'reason' => $failed->reason], AuditOutcome::Denied);

            throw new MailSetupFailed($failed->reason);
        }

        $this->connectOAuth($account, $pending, $server, $tokens, 'code', $by);
    }

    /**
     * JMAP with a bearer token or an app password: checked against the
     * session (it must be able to send) before it is saved.
     *
     * @throws MailSetupFailed
     */
    public function connectWithSecret(string $method, ?string $username, #[SensitiveParameter] string $secret, ?string $discovery, Actor $by): void
    {
        [$account, $pending] = $this->pendingDiscovery($discovery, requireOAuth: false);
        $candidate = (clone $account)->forceFill([
            'transport' => MailAccount::JMAP,
            'jmap_session_url' => $pending['session_url'],
            'jmap_auth' => $method,
            'jmap_username' => $method === 'password' ? $username : null,
            'jmap_secret' => $secret,
        ]);
        $this->verify($candidate, $method, $by);

        $this->replace($account, [
            'transport' => MailAccount::JMAP,
            'jmap_session_url' => $pending['session_url'],
            'jmap_auth' => $method,
            'jmap_username' => $method === 'password' ? $username : null,
            'jmap_secret' => $secret,
        ], $pending, $by);
        $this->audit->record(AuditAction::MailConnected, $by, $account, ['method' => $method]);
    }

    public function disconnect(Actor $by): void
    {
        $account = $this->locked(function (): ?MailAccount {
            $account = MailAccount::query()->find(1);
            $account?->delete();

            return $account;
        });
        if ($account === null) {
            return;
        }
        $this->audit->record(AuditAction::MailDisconnected, $by, $account, []);
    }

    /** @param array{without_key: string, allow_private_hosts: bool} $input */
    public function savePolicy(array $input, Actor $by): void
    {
        if (WithoutKeyPolicy::current($this->settings)->value !== $input['without_key']) {
            $this->settings->set(WithoutKeyPolicy::SETTING, $input['without_key'], $by);
        }
        if (($this->settings->get(self::ALLOW_PRIVATE_HOSTS, false) === true) !== $input['allow_private_hosts']) {
            $this->settings->set(self::ALLOW_PRIVATE_HOSTS, $input['allow_private_hosts'], $by);
        }
    }

    /**
     * Sends the test mail now to the operator's own confirmed address.
     *
     * @throws MailSetupFailed
     */
    public function sendTest(User $operator, Actor $by): void
    {
        $account = MailAccount::current();
        $to = $operator->confirmedEmail();
        if ($to === null) {
            throw new MailSetupFailed('no_own_address');
        }
        if (! $account->isReady()) {
            throw new MailSetupFailed($account->state === MailAccount::REAUTH_REQUIRED ? 'reauth_required' : 'mail_not_configured');
        }
        if (WithoutKeyPolicy::heldBack($operator->id)) {
            $this->audit->record(AuditAction::MailTested, $by, $account, ['transport' => $account->transport, 'reason' => 'held'], AuditOutcome::Denied);

            throw new MailSetupFailed('held');
        }
        // `mail.without_key` holds for the test mail too (ADR-0030).
        if ($operator->pgp_public_key === null && ! app(OutgoingMail::class)->allowsPlainText()) {
            $this->audit->record(AuditAction::MailTested, $by, $account, ['transport' => $account->transport, 'reason' => 'withheld_no_key'], AuditOutcome::Denied);

            throw new MailSetupFailed('withheld_no_key');
        }
        // A stored key that expired or was revoked since fails the mail when
        // it is built: checked first, so the page names the reason.
        if ($operator->pgp_public_key !== null) {
            try {
                RecipientKey::assertUsable($operator->pgp_public_key);
            } catch (InvalidRecipientKey $invalid) {
                $this->audit->record(AuditAction::MailTested, $by, $account, ['transport' => $account->transport, 'reason' => 'key_invalid', 'key' => $invalid->reason], AuditOutcome::Denied);

                throw new MailSetupFailed('key_invalid');
            }
        }

        $send = fn () => Mail::mailer('tesserarr')->to($to)->locale($operator->locale)->sendNow(new TestMail(
            (string) $this->registry->value(SettingKey::DisplayName),
            (string) $account->transport,
            $operator->pgp_public_key,
        ));

        try {
            // Sealed inside this request: with a key, under the one place of the account (KeyCheck::inTurn).
            $operator->pgp_public_key === null ? $send() : app(KeyCheck::class)->inTurn($send);
        } catch (KeyCheckFailed) {
            $this->audit->record(AuditAction::MailTested, $by, $account, ['transport' => $account->transport, 'reason' => 'key_running'], AuditOutcome::Denied);

            throw new MailSetupFailed('key_running');
        } catch (MailDeliveryFailed $failed) {
            $this->audit->record(AuditAction::MailTested, $by, $account, ['transport' => $account->transport], AuditOutcome::Denied);

            throw new MailSetupFailed(match (true) {
                MailAccount::current()->state === MailAccount::REAUTH_REQUIRED => 'reauth_required',
                in_array($failed->reason, self::DELIVERY_OUTCOMES, true) => (string) $failed->reason,
                default => 'delivery_failed',
            });
        }

        $this->audit->record(AuditAction::MailTested, $by, $account, ['transport' => $account->transport]);
    }

    /**
     * @param  array<string, mixed>  $pending
     */
    private function connectOAuth(MailAccount $account, array $pending, AuthorizationServer $server, TokenSet $tokens, string $method, Actor $by): void
    {
        $fields = [
            'transport' => MailAccount::JMAP,
            'jmap_session_url' => $pending['session_url'],
            'jmap_auth' => 'oauth',
            'jmap_username' => null,
            'jmap_secret' => null,
            'oauth_issuer' => $server->issuer,
            'oauth_metadata' => $server->toArray(),
            'oauth_client_id' => $pending['client_id'],
            'oauth_access_token' => $tokens->accessToken,
            'oauth_refresh_token' => $tokens->refreshToken,
            'oauth_expires_at' => $tokens->expiresAt,
        ];
        $this->verify((clone $account)->forceFill([...$fields, 'jmap_auth' => 'token', 'jmap_secret' => $tokens->accessToken]), $method, $by);
        $this->replace($account, $fields, $pending, $by);
        $this->audit->record(AuditAction::MailConnected, $by, $account, ['method' => $method]);
    }

    /** The session must answer with an account that may submit mail. */
    private function verify(MailAccount $candidate, string $method, Actor $by): void
    {
        try {
            $this->transport->jmapClient($candidate)->session();
        } catch (JmapException $failed) {
            $this->audit->record(AuditAction::MailConnected, $by, MailAccount::query()->find(1), ['method' => $method, 'reason' => $failed->reason], AuditOutcome::Denied);

            throw new MailSetupFailed($failed->reason);
        }
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $pending
     */
    private function replace(MailAccount $account, array $fields, array $pending, Actor $by): void
    {
        // Read again under the lock: a worker may have changed the row (marked
        // it reauth_required) while the new sign-in was verified, and a stale
        // model would leave out what it believes unchanged. And the account may
        // be gone (disconnected in another tab): then the write would hit no
        // row and the page would report a connection that does not exist.
        $this->locked(fn () => $account->setRawAttributes($this->stored()->getAttributes(), true)->forceFill([
            'smtp_host' => null, 'smtp_port' => null, 'smtp_encryption' => null, 'smtp_username' => null, 'smtp_password' => null,
            'oauth_issuer' => null, 'oauth_metadata' => null, 'oauth_client_id' => null,
            'oauth_access_token' => null, 'oauth_refresh_token' => null, 'oauth_expires_at' => null,
            ...$fields,
            'from_address' => $pending['address'],
            'from_name' => $pending['name'] ?? null,
            'oauth_pending' => null,
            'state' => MailAccount::READY,
            'updated_by' => $by->type === Actor::USER ? $by->id : null,
        ])->save());
    }

    /** The stored account, for a write under the lock. */
    private function stored(): MailAccount
    {
        return MailAccount::query()->find(1) ?? throw new MailSetupFailed('account_gone');
    }

    /**
     * The server looked up last, for a step that sends it something. $discovery is the mark of the
     * look-up the page showed: a later look-up (another tab, another session) has another one, and
     * nothing is sent to a server the operator did not see.
     *
     * @return array{MailAccount, array<string, mixed>, AuthorizationServer}
     *
     * @throws MailSetupFailed
     */
    private function pendingDiscovery(?string $discovery, bool $requireOAuth = true): array
    {
        $account = MailAccount::current();
        $pending = $this->pending($account);
        if (! is_string($pending['session_url'] ?? null)) {
            throw new MailSetupFailed('discover_first');
        }
        $mark = $pending['discovery'] ?? null;
        if (! is_string($mark) || $discovery === null || ! hash_equals($mark, $discovery)) {
            throw new MailSetupFailed('server_changed');
        }
        if (! is_array($pending['metadata'] ?? null)) {
            if ($requireOAuth) {
                throw new MailSetupFailed('oauth_not_offered');
            }

            return [$account, $pending, new AuthorizationServer('', '')];
        }

        try {
            return [$account, $pending, AuthorizationServer::fromArray($pending['metadata'])];
        } catch (JmapException $failed) {
            throw new MailSetupFailed($failed->reason);
        }
    }

    /**
     * Whether the device sign-in of $pending is no longer the one in progress
     * (another poll completed it, or a new sign-in replaced it), read now.
     *
     * @param  array<string, mixed>  $pending
     */
    private function deviceSignInEnded(array $pending): bool
    {
        $now = $this->pending(MailAccount::current());

        return ($now['device']['device_code'] ?? null) !== ($pending['device']['device_code'] ?? null);
    }

    /** @return array<string, mixed> */
    public function pending(MailAccount $account): array
    {
        if ($account->oauth_pending === null) {
            return [];
        }
        try {
            $data = json_decode($account->oauth_pending, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [];
        }

        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed>|null $pending */
    private function keepPending(MailAccount $account, ?array $pending): void
    {
        $this->locked(fn () => $account->forceFill(['oauth_pending' => $pending === null ? null : json_encode($pending, JSON_THROW_ON_ERROR)])->save());
    }

    /** @return array{user_code: string, verification_uri: string, verification_uri_complete: ?string, expires_at: string, interval: int} */
    public static function deviceView(DeviceAuthorization $device): array
    {
        return [
            'user_code' => $device->userCode,
            'verification_uri' => $device->verificationUri,
            'verification_uri_complete' => $device->verificationUriComplete,
            'expires_at' => $device->expiresAt->toIso8601String(),
            'interval' => $device->interval,
        ];
    }

    /**
     * Column names as the audit log shows them: secrets as "password" etc.,
     * never a value.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    private static function fieldNames(array $columns): array
    {
        return array_values(array_diff($columns, ['updated_by', 'updated_at', 'created_at', 'id']));
    }
}
