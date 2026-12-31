<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Concurrency\ConcurrencyBarrier;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * The one place a session starts (ADR-0037). Every door (password, its TOTP step, passkey, OIDC, Plex, header, the
 * redemption of an invitation) checks its own way and then enters here: under the row of the account, which a
 * recovery, a lock and a new password hold while they write, the state is read again and the session is made with the
 * number of that row. A change that committed before is seen; a later one waits and then ends this session.
 *
 * The one exception is "remember me": the guard recalls such a session by itself. It is safe without the gate, as the
 * remember token and the sign-in number are read from the same row, and whatever ends sign-ins (SignInEpoch::raise)
 * removes the token and raises the number, so a recall cannot outlive a change. A recalled session has proven no
 * second factor and never sets off a waiting recovery note.
 *
 * A test (tests/Feature/Security/SignInGateTest.php) searches the code for any other sign-in.
 */
final class SignInGate
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly StatefulGuard $guard,
        private readonly ConcurrencyBarrier $barrier,
    ) {}

    /**
     * @param  (Closure(): void)|null  $before  runs under the lock, after the checks and right before the sign-in
     *
     * @throws SignInRefused
     */
    public function enter(User $user, SignInWay $way, bool $remember = false, ?Closure $before = null): void
    {
        $this->barrier->reached('sign-in.enter');
        $this->db->transaction(function () use ($user, $way, $remember, $before): void {
            // No key update: it holds off every change of the row, and rows that name the account are still written.
            $row = $this->db->table('users')->where('id', $user->getKey())->lock('for no key update')
                ->first(['locked_at', 'sign_in_epoch', 'password', 'password_disabled_at']);
            if (! $row instanceof stdClass || $row->locked_at !== null) {
                throw new SignInRefused(SignInRefused::LOCKED);
            }
            if (! $this->stands($user, $way, $row)) {
                throw new SignInRefused(SignInRefused::DISABLED);
            }
            if ((int) $row->sign_in_epoch !== $way->epoch || ($way->way === DisabledSignIns::PASSWORD && $row->password !== $way->hash)) {
                throw new SignInRefused(SignInRefused::CHANGED);
            }
            $this->barrier->reached('sign-in.locked');
            $user->forceFill(['sign_in_epoch' => (int) $row->sign_in_epoch]);
            $user->syncOriginalAttribute('sign_in_epoch');
            if ($before !== null) {
                $before();
            }
            $this->guard->login($user, $remember);
        });
    }

    /** Is the way still there and not switched off? */
    private function stands(User $user, SignInWay $way, stdClass $row): bool
    {
        if ($way->way === DisabledSignIns::PASSWORD) {
            return $row->password !== null && $row->password_disabled_at === null;
        }

        return $this->db->table($way->way === DisabledSignIns::PASSKEY ? 'passkeys' : 'identities')
            ->where('id', $way->id)->where('user_id', $user->getKey())->whereNull('disabled_at')->exists();
    }
}
