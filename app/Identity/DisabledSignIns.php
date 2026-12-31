<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Accounts\AccountContainment;
use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Concurrency\ConcurrencyBarrier;
use App\Identity\Oidc\OidcProvider;
use App\Invitations\RecoveryHolder;
use App\Mfa\LiveSession;
use App\Mfa\SessionAuthContext;
use App\Mfa\SignInEpoch;
use App\Models\User;
use App\Tokens\TokenRevoker;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Laravel\Passkeys\Passkey;

/**
 * The ways to sign in that a recovery switches off (ADR-0037): every
 * password, passkey and linked identity but the one the recovery set up or was
 * used with. Nothing is deleted; the holder allows one again or removes it.
 * A second factor stays one: only signing in with a way is refused.
 *
 * Every sign-in asks here (password(), passkey(), identity()).
 *
 * The others are switched off at once when the account has no second factor or
 * the redemption proves it. Otherwise (somebody with a stolen link but without
 * the factor must not lock the holder out) the new way is noted, and they are
 * switched off the moment a session signed in with exactly that way has proven
 * the factor. A way noted that the account no longer has counts as nothing.
 *
 * @phpstan-type Way array{way: string, id: int|null}
 * @phpstan-type Entry array{way: string, id: int|null, method: string|null, name: string|null, created_at: string|null, last_used_at: string|null}
 */
final class DisabledSignIns
{
    public const PASSWORD = 'password';

    public const PASSKEY = 'passkey';

    public const IDENTITY = 'identity';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AccountContainment $containment,
        private readonly TokenRevoker $tokens,
        private readonly AuditLogger $audit,
        private readonly LoginMethodGuard $guard,
        private readonly ConcurrencyBarrier $barrier,
        private readonly RecoveryRejectedNotice $rejectedNotice,
    ) {}

    /** Is the password switched off? A switched-off password counts as none, everywhere (User::hasPassword()). */
    public function password(User $user): bool
    {
        return $user->password_disabled_at !== null;
    }

    public function passkey(Passkey $passkey): bool
    {
        return $passkey->getAttribute('disabled_at') !== null;
    }

    public function identity(Identity $identity): bool
    {
        return $identity->disabled_at !== null;
    }

    /**
     * A recovery set up, or was used with, this way. Runs inside the redemption, under the lock of the account;
     * sessions and API accesses have ended there already.
     *
     * @param  int|null  $id  of the passkey or identity
     * @param  bool  $proven  the account has no second factor, or the redemption proved it
     */
    public function recovered(User $user, string $way, ?int $id, bool $proven): void
    {
        $this->enable($user, $way, $id);
        $user->forceFill([
            'recovery_review_at' => now(),
            'recovery_pending' => $proven ? null : ['way' => $way, 'id' => $id],
        ])->save();
        if ($proven) {
            $this->disableOthers($user, $way, $id);
        }
    }

    /**
     * The noted way, while the account still has it.
     *
     * @return Way|null
     */
    public function pending(User $user): ?array
    {
        $pending = $user->recovery_pending;
        if ($pending === null) {
            return null;
        }
        $there = match ($pending['way']) {
            self::PASSWORD => $user->password !== null,
            self::IDENTITY => $this->db->table('identities')->where('id', $pending['id'])->where('user_id', $user->getKey())->exists(),
            default => false,
        };

        return $there ? $pending : null;
    }

    /** The new way is gone or was replaced: nothing waits any more. */
    public function forgetPending(User $user): void
    {
        if ($user->recovery_pending !== null) {
            $user->forceFill(['recovery_pending' => null])->save();
        }
    }

    /** Did this session sign in with the noted way, so that proving the factor makes it the only one? */
    public function signedInWithNoted(User $user, ?SessionAuthContext $context): bool
    {
        return $context !== null && self::signedInWith($context, $this->pending($user));
    }

    /**
     * Called for a signed-in request whose second factor is settled: where this session signed in with the noted way,
     * the others are switched off now, and every session and API access that is not this one ends.
     *
     * The session keeps its id: a request of the same session that runs beside this one would otherwise be signed out,
     * or hand the browser the old id back (SignInEpoch::keep).
     */
    public function proved(User $user, ?SessionAuthContext $context, Session $session): bool
    {
        if ($user->recovery_pending === null || $context === null || ! $this->signedInWithNoted($user, $context)) {
            return false;
        }

        return $this->db->transaction(function () use ($user, $context, $session): bool {
            // Links before accounts (ADR-0025).
            $this->containment->hold($user);
            LiveSession::lockAccount($user);
            $user->refresh();
            $pending = $this->pending($user);
            if (! self::signedInWith($context, $pending)) {
                return false;
            }
            $this->barrier->reached('recovery.switching');
            $this->disableOthers($user, $pending['way'], $pending['id']);
            $user->forceFill(['recovery_pending' => null])->save();
            $accepted = $this->audit->record(AuditAction::RecoveryAccepted, Actor::user($user), $user, ['way' => $pending['way']]);
            $this->endEverythingElse($user, AccountContainment::RECOVERED, $session, $accepted);

            return true;
        });
    }

    /**
     * "That was not me": the noted way is removed with its note, and every other session and every API access ends.
     * False where nothing waits.
     *
     * @throws LastLoginMethodProtected when the account would be left without a way to sign in; nothing changes then
     */
    public function reject(User $user, Session $session): bool
    {
        return $this->db->transaction(function () use ($user, $session): bool {
            $this->containment->hold($user);
            LiveSession::lockAccount($user);
            $user->refresh();
            $pending = $this->pending($user);
            if ($pending === null) {
                return false;
            }
            $this->barrier->reached('recovery.rejecting');
            $by = Actor::user($user);
            $identity = null;
            if ($pending['way'] === self::PASSWORD) {
                $user->forceFill(['password' => null, 'password_disabled_at' => null])->save();
                $this->audit->record(AuditAction::PasswordRemoved, $by, $user);
            } else {
                $identity = Identity::query()->whereKey($pending['id'])->where('user_id', $user->getKey())->firstOrFail();
                $identity->delete();
                $this->audit->record(AuditAction::IdentityUnlinked, $by, $user, ['method' => $identity->method, 'identity' => $pending['id']]);
            }
            $user->forceFill(['recovery_pending' => null])->save();
            // After the change, then the guard's lock (LoginMethodGuard); no leniency: one way has to stay.
            $this->guard->lockAll();
            if ($this->guard->methods($user) < 1) {
                throw new LastLoginMethodProtected;
            }
            $rejected = $this->audit->record(AuditAction::RecoveryRejected, $by, $user, ['way' => $pending['way']]);
            $this->endEverythingElse($user, AccountContainment::RECOVERY_REJECTED, $session, $rejected);
            $this->rejectedNotice->send($user, RecoveryHolder::of($user), $pending['way'], $identity);

            return true;
        });
    }

    /**
     * Every session, "remember me", API access and open link of the account ends, but this session, and its
     * "remember me" where this browser holds one. Inside the transaction of the change.
     */
    private function endEverythingElse(User $user, string $reason, Session $session, AuditEntry $change): void
    {
        $by = Actor::user($user);
        foreach ($user->tokens()->orderBy('id')->get() as $token) {
            try {
                $this->tokens->revoke($token, $by);
            } catch (ModelNotFoundException) {
                // Revoked by somebody else since it was read.
            }
        }
        $guard = Auth::guard('web');
        // Read before contain() takes the token.
        $remembered = $guard instanceof HostSessionGuard && $guard->remembers($user);
        $this->containment->contain($user, $by, $reason);
        // Before the commit: whoever sees the new number also finds this session kept.
        SignInEpoch::keep($session, $user, $change);
        if ($remembered) {
            $guard->renewRemember($user);
        }
    }

    /**
     * @param  Way|null  $way
     *
     * @phpstan-assert-if-true Way $way
     */
    private static function signedInWith(SessionAuthContext $context, ?array $way): bool
    {
        // "Remember me" signs in with nothing the person has at hand.
        if ($way === null || $context->recalled) {
            return false;
        }

        return match ($way['way']) {
            self::PASSWORD => $context->method === LoginMethod::Password,
            default => $context->identityId !== null && $context->identityId === $way['id'],
        };
    }

    private function disableOthers(User $user, string $way, ?int $id): void
    {
        $now = now();
        // Written by the switching off alone: a restore compares it (ADR-0037).
        $user->forceFill(['sign_ins_disabled_at' => $now])->save();
        $count = 0;
        $count += $this->db->table('passkeys')->where('user_id', $user->getKey())->whereNull('disabled_at')
            ->when($way === self::PASSKEY, fn ($query) => $query->where('id', '!=', $id))->update(['disabled_at' => $now]);
        $count += $this->linked($user)->whereNull('disabled_at')
            ->when($way === self::IDENTITY, fn ($query) => $query->where('id', '!=', $id))->update(['disabled_at' => $now]);
        if ($way !== self::PASSWORD && $user->password !== null && $user->password_disabled_at === null) {
            $user->forceFill(['password_disabled_at' => $now])->save();
            $count++;
        }
        if ($count > 0) {
            $this->audit->record(AuditAction::SignInsDisabled, Actor::user($user), $user, ['count' => $count]);
        }
    }

    /** Switches one way of $user on again. False when it was not off (or is not theirs). */
    public function enable(User $user, string $way, ?int $id): bool
    {
        if ($way === self::PASSWORD) {
            if ($user->password_disabled_at === null) {
                return false;
            }
            $user->forceFill(['password_disabled_at' => null])->save();

            return true;
        }
        $rows = $way === self::PASSKEY ? $this->db->table('passkeys')->where('user_id', $user->getKey()) : $this->linked($user);

        return $rows->where('id', $id)->whereNotNull('disabled_at')->update(['disabled_at' => null]) === 1;
    }

    /** How many ways a recovery through a new one would switch off. */
    public function count(User $user): int
    {
        return $this->db->table('passkeys')->where('user_id', $user->getKey())->whereNull('disabled_at')->count()
            + $this->linked($user)->whereNull('disabled_at')->count()
            + ($user->hasPassword() ? 1 : 0);
    }

    /**
     * The switched-off ways, for the account page.
     *
     * @return list<Entry>
     */
    public function entries(User $user): array
    {
        $entries = [];
        if ($user->password !== null && $user->password_disabled_at !== null) {
            $entries[] = ['way' => self::PASSWORD, 'id' => null, 'method' => null, 'name' => null, 'created_at' => null, 'last_used_at' => null];
        }
        $passkeys = $this->db->table('passkeys')->where('user_id', $user->getKey())->whereNotNull('disabled_at')->orderBy('id')->get(['id', 'name', 'created_at', 'last_used_at']);
        foreach ($passkeys as $row) {
            $entries[] = ['way' => self::PASSKEY, 'id' => (int) $row->id, 'method' => null, 'name' => (string) $row->name, 'created_at' => self::time($row->created_at), 'last_used_at' => self::time($row->last_used_at)];
        }
        $identities = $this->linked($user)->whereNotNull('disabled_at')->orderBy('id')->get(['id', 'method', 'provider_key', 'created_at', 'last_used_at']);
        $names = OidcProvider::namesByKey($identities->pluck('provider_key'));
        foreach ($identities as $row) {
            $entries[] = ['way' => self::IDENTITY, 'id' => (int) $row->id, 'method' => (string) $row->method, 'name' => $names[$row->provider_key] ?? null, 'created_at' => self::time($row->created_at), 'last_used_at' => self::time($row->last_used_at)];
        }

        return $entries;
    }

    /** A sign-in through a linked identity has happened. */
    public function used(Identity $identity): void
    {
        $this->db->table('identities')->where('id', $identity->getKey())->update(['last_used_at' => now()]);
    }

    /** The linked identities: those of the password and of passkeys only record how the account began. */
    private function linked(User $user): Builder
    {
        return $this->db->table('identities')->where('user_id', $user->getKey())
            ->whereNotIn('method', [LoginMethod::Password->value, LoginMethod::Passkey->value]);
    }

    private static function time(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value)->toIso8601String();
    }
}
