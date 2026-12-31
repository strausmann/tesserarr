<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Accounts\SignInReview;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * Keeps ConfirmationProofs in the session (Spec, "Bestätigung von
 * Sicherheitsänderungen"): at most one per action, each bound to the account
 * and checked by its HMAC on every use.
 *
 * - consume(): the change uses the proof up; a second change needs a new one.
 * - begin()/within()/end(): a change that takes several requests (register
 *   a passkey: options, then the credential; set up TOTP: the secret, the QR
 *   code, the first code) uses the proof up on its first request and opens a
 *   flow for that one action, which ends with end() or when the proof would
 *   have expired. No other action is opened by it.
 *
 * Which kinds an account may use: a passkey when it has one, a TOTP code
 * when its authenticator app is confirmed; the password only when it has
 * neither, and only to set up the first second factor (or, without a confirmed
 * address, the first PGP key); an account without a
 * password in that situation a fresh upstream sign-in of the session, once
 * (UpstreamBootstrap, task 13).
 */
final class ConfirmationProofs
{
    private const PROOFS = 'confirmation.proofs';

    private const FLOWS = 'confirmation.flows';

    public function __construct(
        private readonly Cache $cache,
        private readonly UpstreamBootstrap $upstream,
        private readonly SignInReview $review,
    ) {}

    public function issue(Session $session, User $user, SecurityAction $action, ProofKind $kind): ConfirmationProof
    {
        $proof = new ConfirmationProof($kind, (int) $user->getKey(), $action, CarbonImmutable::now(), Str::random(32));
        $session->put(self::PROOFS.'.'.$action->value, $proof->toSession(self::key()));

        return $proof;
    }

    /** Uses the proof of $action up; null when there is none for $user that is still valid. */
    public function consume(Session $session, User $user, SecurityAction $action): ?ConfirmationProof
    {
        $entry = $session->pull(self::PROOFS.'.'.$action->value);
        $proof = ConfirmationProof::fromSession($entry, self::key());
        if ($proof === null || ! $proof->isValidFor((int) $user->getKey(), $action, CarbonImmutable::now())) {
            return null;
        }

        // Two requests of one session can load the same proof before either
        // saves the session (pull() only changes this request's copy). The
        // marker is set with an atomic add in the shared cache: of two
        // requests with one proof exactly one gets through.
        $used = 'confirmation.used.'.hash('sha256', $proof->hash(self::key()));

        return $this->cache->add($used, true, ConfirmationProof::TTL_SECONDS + 60) ? $proof : null;
    }

    /** Is there a valid proof of $action, without using it? */
    public function has(Session $session, User $user, SecurityAction $action): bool
    {
        $proof = ConfirmationProof::fromSession($session->get(self::PROOFS.'.'.$action->value), self::key());

        return $proof !== null && $proof->isValidFor((int) $user->getKey(), $action, CarbonImmutable::now());
    }

    /** Uses the proof up and opens the flow of $action until the proof would have expired. */
    public function begin(Session $session, User $user, SecurityAction $action): bool
    {
        $proof = $this->consume($session, $user, $action);
        if ($proof === null) {
            return false;
        }
        $session->put(self::FLOWS.'.'.$action->value, $proof->toSession(self::key()));

        return true;
    }

    /** Is the flow of $action open for $user, and not ended by another request? */
    public function within(Session $session, User $user, SecurityAction $action): bool
    {
        $proof = $this->flow($session, $user, $action);

        return $proof !== null && ! $this->cache->has($this->ended($proof));
    }

    /**
     * Closes the flow of $action; true for exactly one request (task review
     * M1). Two parallel last steps can both read the open flow from one
     * session; the marker is set with an atomic add in the shared cache, so
     * only one of them gets through, and later steps of that flow (within)
     * find it ended, whatever their copy of the session says.
     */
    public function end(Session $session, User $user, SecurityAction $action): bool
    {
        $proof = $this->flow($session, $user, $action);
        $session->forget(self::FLOWS.'.'.$action->value);

        return $proof !== null && $this->cache->add($this->ended($proof), true, ConfirmationProof::TTL_SECONDS + 60);
    }

    private function flow(Session $session, User $user, SecurityAction $action): ?ConfirmationProof
    {
        $proof = ConfirmationProof::fromSession($session->get(self::FLOWS.'.'.$action->value), self::key());

        return $proof !== null && $proof->isValidFor((int) $user->getKey(), $action, CarbonImmutable::now()) ? $proof : null;
    }

    private function ended(ConfirmationProof $flow): string
    {
        return 'confirmation.ended.'.hash('sha256', $flow->hash(self::key()));
    }

    /**
     * The kinds of proof $user can give for $action. $session lets a fresh
     * upstream sign-in of this session count (UpstreamBootstrap); without it
     * that kind is never offered.
     *
     * @return list<ProofKind>
     */
    public function kindsFor(User $user, SecurityAction $action, ?Session $session = null): array
    {
        $kinds = [];
        if ($user->passkeys()->exists()) {
            $kinds[] = ProofKind::Passkey;
        }
        if ($user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null) {
            $kinds[] = ProofKind::Totp;
        }
        // A session of an auto-linked identity that waits for the own factor
        // sets up no first one, with no kind of proof (task review I1).
        $pending = $session !== null && SessionAuthContext::of($session, $user)?->pendingIdentityId !== null;
        // The first PGP key of an account that has no factor and no confirmed address yet (ADR-0030): it needs
        // one before a first address where mail is only sent encrypted.
        $firstKey = $action === SecurityAction::PgpKey && $user->pgp_public_key === null && $user->confirmedEmail() === null;
        if ($kinds === [] && ($action->setsUpAFirstFactor() || $firstKey) && $user->password !== null && ! $pending) {
            $kinds[] = ProofKind::PasswordBootstrap;
        }
        // Operator ruling 02.12.2026 (Spec 9.3 item 3): the same condition for
        // an account without a password, with a fresh upstream sign-in of this
        // session instead (UpstreamBootstrap, once).
        if ($kinds === [] && $action->setsUpAFirstFactor() && $user->password === null && ! $pending
            && $session !== null && $this->upstream->usable($session, $user)) {
            $kinds[] = ProofKind::UpstreamBootstrap;
        }

        // While a recovery is being looked at, what was there before cannot answer for it (ADR-0037).
        return $this->review->guards($user, $action) ? $this->review->kinds($user, $action, $session, $kinds) : $kinds;
    }

    private static function key(): string
    {
        return (string) config('app.key');
    }
}
