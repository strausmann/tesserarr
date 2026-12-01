<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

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
 * neither, and only to set up the first second factor.
 */
final class ConfirmationProofs
{
    private const PROOFS = 'confirmation.proofs';

    private const FLOWS = 'confirmation.flows';

    public function issue(Session $session, User $user, SecurityAction $action, ProofKind $kind): ConfirmationProof
    {
        $proof = new ConfirmationProof($kind, (int) $user->getKey(), $action, CarbonImmutable::now());
        $session->put(self::PROOFS.'.'.$action->value, $proof->toSession(self::key()));

        return $proof;
    }

    /** Uses the proof of $action up; null when there is none for $user that is still valid. */
    public function consume(Session $session, User $user, SecurityAction $action): ?ConfirmationProof
    {
        $entry = $session->pull(self::PROOFS.'.'.$action->value);
        $proof = ConfirmationProof::fromSession($entry, self::key());

        return $proof !== null && $proof->isValidFor((int) $user->getKey(), $action, CarbonImmutable::now()) ? $proof : null;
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

    /** Is the flow of $action open for $user? */
    public function within(Session $session, User $user, SecurityAction $action): bool
    {
        $proof = ConfirmationProof::fromSession($session->get(self::FLOWS.'.'.$action->value), self::key());

        return $proof !== null && $proof->isValidFor((int) $user->getKey(), $action, CarbonImmutable::now());
    }

    /** Closes the flow of $action; true when it was open. */
    public function end(Session $session, User $user, SecurityAction $action): bool
    {
        $open = $this->within($session, $user, $action);
        $session->forget(self::FLOWS.'.'.$action->value);

        return $open;
    }

    /**
     * The kinds of proof $user can give for $action.
     *
     * @return list<ProofKind>
     */
    public function kindsFor(User $user, SecurityAction $action): array
    {
        $kinds = [];
        if ($user->passkeys()->exists()) {
            $kinds[] = ProofKind::Passkey;
        }
        if ($user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null) {
            $kinds[] = ProofKind::Totp;
        }
        if ($kinds === [] && $action->setsUpAFirstFactor() && $user->password !== null) {
            $kinds[] = ProofKind::PasswordBootstrap;
        }

        return $kinds;
    }

    private static function key(): string
    {
        return (string) config('app.key');
    }
}
