<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Plex;

use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Identity\Oidc\OidcHttpClient;
use App\Mfa\MfaEvidence;
use App\Session\SingleUse;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Request as HttpRequest;
use Illuminate\Support\Str;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;

/**
 * The PIN sign-in of plex.tv (task 14, Spec 9.2), as Plex documents it
 * (https://forums.plex.tv/t/authenticating-with-plex/609370, checked
 * 08.12.2026 against the live API):
 *
 * 1. start(): `POST https://plex.tv/api/v2/pins` with `strong=true` returns
 *    `id`, `code`, `expiresIn` and `expiresAt`. The person approves the code
 *    at `https://app.plex.tv/auth#?clientID=…&code=…&context[device][product]=…
 *    &forwardUrl=…`, which sends the browser back to us.
 * 2. poll(): `GET https://plex.tv/api/v2/pins/<id>?code=<code>` carries the
 *    person's `authToken` once approved (null before). With it,
 *    `GET https://plex.tv/api/v2/user` names the account: its numeric `id`
 *    is the subject of the identity, never the user name (a user name can be
 *    changed and handed to somebody else).
 *
 * The Plex token is used for that one account question and dropped: it is
 * not stored, not logged, not part of any answer or exception. The PIN (its
 * id, code, lifetime and what the sign-in is for) lives in the session of
 * the browser that started it, once: poll() uses it up. A PIN counts only
 * for the lifetime plex.tv reported (at most MAX_LIFETIME), and a pin id of
 * another browser is no pin here.
 *
 * Every request goes through OidcHttpClient (GuardedOidcClient in
 * production): https only, a public address pinned for the connection, no
 * redirect, no proxy from the environment, 5 s / 10 s, 1 MiB.
 *
 * Plex sends no `amr` and no "this sign-in used a second factor": the
 * sign-in is NotProven, and the trust setting offers only "ask for the own
 * factor" and "trust" until trial V3 has measured what Plex can say.
 */
final class PlexPinFlow
{
    public const PROVIDER_KEY = 'plex';

    public const MAX_LIFETIME = 3600;

    private const SESSION_KEY = 'plex.pin';

    private const APPROVAL_KEY = 'plex.approval';

    private const AUTH_APP = 'https://app.plex.tv/auth';

    public const SIGN_IN = 'sign_in';

    public const REDEEM = 'redeem';

    public const LINK = 'link';

    public function __construct(private readonly OidcHttpClient $http) {}

    /**
     * Asks plex.tv for a PIN and keeps it in the session of this browser.
     *
     * @throws PlexSignInFailed
     */
    public function start(string $intent = self::SIGN_IN, #[SensitiveParameter] ?string $invitation = null, bool $factorAcknowledged = false): PlexPin
    {
        $response = $this->send(new HttpRequest('POST', $this->api('/pins'), $this->headers(['Content-Type' => 'application/x-www-form-urlencoded']), 'strong=true'));
        $body = $this->json($response);

        $id = $body['id'] ?? null;
        $code = $body['code'] ?? null;
        $now = CarbonImmutable::now();
        if (! is_int($id) || $id <= 0 || ! is_string($code) || preg_match('/^[A-Za-z0-9]{1,64}$/', $code) !== 1) {
            throw new PlexSignInFailed(PlexSignInFailed::UNAVAILABLE);
        }
        $expiresAt = $this->lifetimeEnd($body, $now);

        $pin = new PlexPin($id, $code, $this->authUrl($code), $expiresAt);
        app('request')->session()->put(self::SESSION_KEY, [
            'id' => $pin->id,
            'code' => $pin->code,
            'expires_at' => $expiresAt->getTimestamp(),
            'started_at' => $now->getTimestamp(),
            'intent' => $intent,
            'invitation' => $invitation,
            'acknowledged' => $factorAcknowledged,
        ]);

        return $pin;
    }

    /** The id of the PIN this browser started, whether it is still alive or not; null when it started none. */
    public function pendingId(): ?int
    {
        $entry = app('request')->session()->get(self::SESSION_KEY);

        return is_array($entry) && is_int($entry['id'] ?? null) ? $entry['id'] : null;
    }

    /**
     * What the PIN in this session is for (`sign_in`, `redeem`, `link`) and the invitation token a redemption carries.
     *
     * @return array{intent: string, invitation: string|null, acknowledged: bool}|null
     */
    public function purpose(int $pinId): ?array
    {
        $pending = $this->pending($pinId);
        if ($pending === null) {
            return null;
        }

        return ['intent' => $pending['intent'], 'invitation' => $pending['invitation'], 'acknowledged' => $pending['acknowledged']];
    }

    /**
     * The identity of the person who approved the PIN, or null while nobody
     * has. A PIN of another browser, an unknown one and one past its
     * lifetime throw PlexSignInFailed::PIN, without asking plex.tv.
     *
     * @throws PlexSignInFailed
     */
    public function poll(int $pinId): ?IdentityClaim
    {
        $pending = $this->pending($pinId);
        if ($pending === null) {
            app('request')->session()->forget(self::SESSION_KEY);

            throw new PlexSignInFailed(PlexSignInFailed::PIN);
        }

        $url = $this->api('/pins').'/'.$pinId.'?'.http_build_query(['code' => $pending['code']]);
        $answer = $this->json($this->send(new HttpRequest('GET', $url, $this->headers())));
        $token = $answer['authToken'] ?? null;
        if (! is_string($token) || $token === '') {
            return null;
        }

        // Two callbacks of one session can both read the PIN before either saves the
        // session (the route holds no session lock): an atomic claim in the shared
        // cache lets exactly one of them use this approval, the other finds a used PIN.
        if (! cache()->add('plex.pin.used.'.hash('sha256', $pinId.'|'.$pending['code']), true, self::MAX_LIFETIME + 60)) {
            app('request')->session()->forget(self::SESSION_KEY);

            throw new PlexSignInFailed(PlexSignInFailed::PIN);
        }

        // Approved: the PIN is used up, whatever the account question brings.
        // The moment this server first saw the approval is its own clock's, not
        // plex.tv's and not the PIN's expiry (which lies in the future): it is
        // the only time the first-factor proof may be measured from.
        $session = app('request')->session();
        $session->forget(self::SESSION_KEY);
        $session->put(self::APPROVAL_KEY, ['id' => Str::random(32), 'started' => $pending['started_at'], 'observed' => CarbonImmutable::now()->getTimestamp()]);

        return $this->claimOf($token);
    }

    /**
     * When the PIN of the last approval was started and when this server saw
     * it approved (both by its own clock), once; null when there was none.
     *
     * @return array{started: CarbonImmutable, observed: CarbonImmutable}|null
     */
    public function pullApproval(): ?array
    {
        $entry = app('request')->session()->pull(self::APPROVAL_KEY);
        if (! is_array($entry) || ! is_string($entry['id'] ?? null) || ! is_int($entry['started'] ?? null) || ! is_int($entry['observed'] ?? null)) {
            return null;
        }
        // One of two requests that read the same approval gets the first-factor proof (ADR-0043).
        if (! SingleUse::claim('plex_approval', $entry['id'], SingleUse::forSessionLifetime())) {
            return null;
        }

        return ['started' => CarbonImmutable::createFromTimestamp($entry['started']), 'observed' => CarbonImmutable::createFromTimestamp($entry['observed'])];
    }

    /** @throws PlexSignInFailed */
    private function claimOf(#[SensitiveParameter] string $token): IdentityClaim
    {
        $response = $this->send(new HttpRequest('GET', $this->api('/user'), $this->headers(['X-Plex-Token' => $token])));
        if ($response->getStatusCode() === 401) {
            throw new PlexSignInFailed(PlexSignInFailed::ACCOUNT);
        }
        $account = $this->json($response);

        $id = $account['id'] ?? null;
        if (! is_int($id) || $id <= 0) {
            throw new PlexSignInFailed(PlexSignInFailed::ACCOUNT);
        }
        $username = is_string($account['username'] ?? null) && $account['username'] !== '' && strlen($account['username']) <= 255 ? $account['username'] : null;
        $email = is_string($account['email'] ?? null) && strlen($account['email']) <= 320 ? $account['email'] : null;
        $title = is_string($account['title'] ?? null) && $account['title'] !== '' && strlen($account['title']) <= 255 ? $account['title'] : null;

        // The email of Plex is the provider's word, never the account address, and never a reason to link.
        return new IdentityClaim(LoginMethod::Plex, self::PROVIDER_KEY, (string) $id, $username, $email, $title, MfaEvidence::NotProven);
    }

    /** @return array{id: int, code: string, expires_at: int, started_at: int, intent: string, invitation: string|null, acknowledged: bool}|null */
    private function pending(int $pinId): ?array
    {
        $entry = app('request')->session()->get(self::SESSION_KEY);
        if (! is_array($entry) || ($entry['id'] ?? null) !== $pinId || ! is_string($entry['code'] ?? null)
            || ! is_int($entry['expires_at'] ?? null) || ! is_int($entry['started_at'] ?? null) || ! is_string($entry['intent'] ?? null)) {
            return null;
        }
        if (CarbonImmutable::now()->getTimestamp() >= $entry['expires_at']) {
            return null;
        }
        $invitation = $entry['invitation'] ?? null;

        return ['id' => $pinId, 'code' => $entry['code'], 'expires_at' => $entry['expires_at'], 'started_at' => $entry['started_at'], 'intent' => $entry['intent'], 'invitation' => is_string($invitation) ? $invitation : null, 'acknowledged' => ($entry['acknowledged'] ?? false) === true];
    }

    /** The end of the PIN's life as plex.tv reports it: `expiresIn` seconds, `expiresAt`, whichever is sooner, at most MAX_LIFETIME. */
    /** @param  array<string, mixed>  $body */
    private function lifetimeEnd(array $body, CarbonImmutable $now): CarbonImmutable
    {
        $in = $body['expiresIn'] ?? null;
        if (! is_int($in) || $in <= 0) {
            throw new PlexSignInFailed(PlexSignInFailed::UNAVAILABLE);
        }
        $end = $now->addSeconds(min($in, self::MAX_LIFETIME));
        if (is_string($body['expiresAt'] ?? null)) {
            try {
                $reported = CarbonImmutable::parse($body['expiresAt']);
                $end = $reported < $end ? $reported : $end;
            } catch (Throwable) {
                // An unreadable date: expiresIn stands.
            }
        }

        return $end;
    }

    private function authUrl(#[SensitiveParameter] string $code): string
    {
        return self::AUTH_APP.'#?'.http_build_query([
            'clientID' => $this->clientIdentifier(),
            'code' => $code,
            'context' => ['device' => ['product' => 'Tesserarr']],
            'forwardUrl' => rtrim((string) config('app.url'), '/').route('plex.callback', [], false),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** One identifier per installation, the same on every request, not a secret: a hash of the public address. */
    public function clientIdentifier(): string
    {
        return substr(hash('sha256', 'tesserarr|plex|'.rtrim((string) config('app.url'), '/')), 0, 32);
    }

    /**
     * @param  array<string, string>  $more
     * @return array<string, string>
     */
    private function headers(array $more = []): array
    {
        return $more + [
            'Accept' => 'application/json',
            'X-Plex-Client-Identifier' => $this->clientIdentifier(),
            'X-Plex-Product' => 'Tesserarr',
            'X-Plex-Version' => (string) config('app.version'),
        ];
    }

    /**
     * An address of the plex.tv API. The base is a fixed config value
     * (`tesserarr.plex.api_base`, no environment variable): only the
     * transport test moves it, to a local server on a high port.
     */
    private function api(string $path): string
    {
        return rtrim((string) config('tesserarr.plex.api_base', 'https://plex.tv/api/v2'), '/').$path;
    }

    private function send(HttpRequest $request): ResponseInterface
    {
        try {
            return $this->http->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            // The message of the transport error names the address, never a header.
            throw new PlexSignInFailed(PlexSignInFailed::UNAVAILABLE, $e);
        }
    }

    /**
     * The JSON object of a 2xx answer.
     *
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        $code = $response->getStatusCode();
        if ($code < 200 || $code >= 300) {
            throw new PlexSignInFailed(PlexSignInFailed::UNAVAILABLE);
        }
        $decoded = json_decode((string) $response->getBody(), true);
        if (! is_array($decoded)) {
            throw new PlexSignInFailed(PlexSignInFailed::UNAVAILABLE);
        }

        return $decoded;
    }
}
