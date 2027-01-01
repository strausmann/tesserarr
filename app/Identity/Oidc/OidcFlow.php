<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use App\Session\SingleUse;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * One OIDC sign-in in progress (task 13): state, nonce and PKCE code
 * verifier, kept in the session and nowhere else, under the id of the
 * provider it was started for. A callback of another provider finds no flow
 * of its own (or another state) and is refused; a flow is used once
 * (pull()) and runs out after TTL_SECONDS.
 *
 * $intent says what the sign-in is for: signing in (`sign_in`), redeeming
 * the invitation $invitation (`redeem`), or linking an identity to the
 * signed-in account (`link`, task 16).
 */
final readonly class OidcFlow
{
    public const TTL_SECONDS = 600;

    private const SESSION_KEY = 'oidc.flows.';

    public const SIGN_IN = 'sign_in';

    public const REDEEM = 'redeem';

    public const LINK = 'link';

    public function __construct(
        public int $providerId,
        public string $state,
        public string $nonce,
        public string $codeVerifier,
        public string $intent,
        #[SensitiveParameter] public ?string $invitation,
        public int $createdAt,
        /** The person ticked that the account's second factor will be asked for (redeem only, ADR-0029). */
        public bool $factorAcknowledged = false,
    ) {}

    /** A new flow for $provider, stored in $session (it replaces an older flow of the same provider). */
    public static function begin(Session $session, OidcProvider $provider, string $intent = self::SIGN_IN, #[SensitiveParameter] ?string $invitation = null, bool $factorAcknowledged = false): self
    {
        $flow = new self((int) $provider->getKey(), Str::random(43), Str::random(43), Str::random(64), $intent, $invitation, time(), $factorAcknowledged);
        $session->put(self::SESSION_KEY.$flow->providerId, [
            'state' => $flow->state,
            'nonce' => $flow->nonce,
            'verifier' => $flow->codeVerifier,
            'intent' => $flow->intent,
            'invitation' => $flow->invitation,
            'acknowledged' => $flow->factorAcknowledged,
            'at' => $flow->createdAt,
        ]);

        return $flow;
    }

    /**
     * The flow of $provider whose state is $state, removed from the session;
     * null when there is none, the state differs or it ran out.
     */
    public static function pull(Session $session, OidcProvider $provider, string $state): ?self
    {
        $entry = $session->pull(self::SESSION_KEY.$provider->getKey());
        if (! is_array($entry) || ! is_string($entry['state'] ?? null) || ! is_string($entry['nonce'] ?? null)
            || ! is_string($entry['verifier'] ?? null) || ! is_string($entry['intent'] ?? null) || ! is_int($entry['at'] ?? null)) {
            return null;
        }
        if ($state === '' || ! hash_equals($entry['state'], $state) || time() - $entry['at'] > self::TTL_SECONDS) {
            return null;
        }
        // Two callbacks of one session can both read the flow before either saves: one of them takes it (ADR-0043).
        if (! SingleUse::claim('oidc_state', $state, self::TTL_SECONDS + 60)) {
            return null;
        }
        $invitation = $entry['invitation'] ?? null;

        return new self((int) $provider->getKey(), $entry['state'], $entry['nonce'], $entry['verifier'], $entry['intent'], is_string($invitation) ? $invitation : null, $entry['at'], ($entry['acknowledged'] ?? false) === true);
    }

    /** RFC 7636, S256. */
    public function codeChallenge(): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $this->codeVerifier, true)), '+/', '-_'), '=');
    }
}
