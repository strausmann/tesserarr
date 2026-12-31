<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Accounts;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Identity\Identity;
use App\Identity\LoginMethod;
use App\Identity\Oidc\OidcProvider;
use App\Mfa\ProofKind;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use LogicException;

/**
 * The review of an account after a recovery (ADR-0037). A recovery removes
 * nothing. From then on the account keeps the list of what is **its own**:
 * what the recovery set up, and what a session signed in with that set up or
 * changed since. Everything else the account has now (passkeys, authenticator
 * app, linked sign-ins, password, recovery codes, address, PGP key, API
 * tokens) is to be looked at, whenever it came.
 *
 * While the review is open (until it is answered), only a session signed in with one of the
 * own ways, that very one, may answer, replace or remove: somebody who still
 * gets in with something else cannot, and the list stays for the holder.
 *
 * The identities of the password and of passkeys only record how the account
 * began and are not ways of their own.
 *
 * Each thing is named by a mark that changes when it is replaced: an id, a
 * time, or a hash of the address or key. Nothing of a password is kept.
 *
 * @phpstan-type Marks array{passkeys: list<int>, identities: list<int>, tokens: list<int>, totp: string|null, password: string|null, codes: string|null, email: string|null, pgp: string|null}
 * @phpstan-type Entry array{kind: string, id: int|null, method: string|null, name: string|null, created_at: string|null, last_used_at: string|null}
 */
final class SignInReview
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * What the account has now.
     *
     * @return Marks
     */
    public function snapshot(User $user): array
    {
        return [
            'passkeys' => array_values($user->passkeys()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all()),
            'identities' => array_values($this->linked($user)->map(fn (Identity $identity): int => (int) $identity->id)->all()),
            'tokens' => array_values($user->tokens()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all()),
            'totp' => $user->two_factor_confirmed_at?->toIso8601String(),
            // Since when, never anything of the password itself.
            'password' => $user->password === null ? null : ($user->password_changed_at?->toIso8601String() ?? 'unrecorded'),
            'codes' => $this->codesMadeAt($user),
            'email' => $user->email === null || $user->email_confirmed_at === null ? null : self::addressMark($user->email),
            'pgp' => $user->pgp_public_key === null ? null : hash('sha256', $user->pgp_public_key),
        ];
    }

    /** How many entries the account has that a recovery link does not remove (API tokens end with it). */
    public function count(User $user): int
    {
        $now = $this->snapshot($user);

        return count($now['passkeys']) + count($now['identities'])
            + count(array_filter([$now['totp'], $now['password'], $now['codes'], $now['email'], $now['pgp']], fn (?string $one) => $one !== null));
    }

    /**
     * Opens the review: what the recovery added to $before, and the identity
     * it was signed with, is the account's own.
     *
     * @param  Marks  $before
     * @param  int|null  $known  an identity the person signed the redemption with
     */
    public function open(User $user, array $before, ?int $known = null): void
    {
        $after = $this->snapshot($user);
        $identities = array_values(array_diff($after['identities'], $before['identities']));
        if ($known !== null) {
            $identities[] = $known;
        }
        $this->store($user, [
            'passkeys' => array_values(array_diff($after['passkeys'], $before['passkeys'])),
            'identities' => $identities,
            'tokens' => [],
            'totp' => null,
            'password' => $after['password'] === $before['password'] ? null : $after['password'],
            'codes' => $after['codes'] === $before['codes'] ? null : $after['codes'],
            'email' => null,
            'pgp' => null,
        ]);
        if ($this->entries($user) === []) {
            $this->store($user, null);
        }
    }

    /** Ends a review with nothing left to check, for the session that may answer it. */
    public function closeIfDone(User $user, Session $session): void
    {
        if ($this->mayAnswer($user, $session) && ! $this->pending($user)) {
            $this->dismiss($user);
        }
    }

    public function dismiss(User $user): void
    {
        $this->store($user, null);
    }

    /** Is something waiting for an answer? */
    public function pending(User $user): bool
    {
        return $this->entries($user) !== [];
    }

    /**
     * Everything the account has now that is not its own.
     *
     * @return list<Entry>
     */
    public function entries(User $user): array
    {
        $own = $this->own($user);
        if ($own === null) {
            return [];
        }
        $now = $this->snapshot($user);
        $entries = [];
        foreach ($user->passkeys()->whereNotIn('id', $own['passkeys'])->orderBy('id')->get() as $passkey) {
            $entries[] = self::entry('passkey', (int) $passkey->id, (string) $passkey->name, $passkey->created_at?->toIso8601String(), $passkey->last_used_at?->toIso8601String());
        }
        if ($now['totp'] !== null && $now['totp'] !== $own['totp']) {
            $entries[] = self::entry('totp', null, null, $now['totp']);
        }
        $identities = $this->linked($user)->reject(fn (Identity $identity) => in_array((int) $identity->id, $own['identities'], true));
        $names = OidcProvider::namesByKey($identities->pluck('provider_key'));
        foreach ($identities as $identity) {
            $used = $this->db->table('identities')->where('id', $identity->id)->value('last_used_at');
            $entries[] = self::entry(
                'identity',
                (int) $identity->id,
                $names[$identity->provider_key] ?? null,
                $identity->created_at?->toIso8601String(),
                $used === null ? null : CarbonImmutable::parse((string) $used)->toIso8601String(),
                $identity->method,
            );
        }
        if ($now['password'] !== null && $now['password'] !== $own['password']) {
            $entries[] = self::entry('password', null, null, $user->password_changed_at?->toIso8601String());
        }
        if ($now['codes'] !== null && $now['codes'] !== $own['codes']) {
            $left = $this->db->table('recovery_codes')->where('user_id', $user->getKey())->whereNull('used_at')->count();
            $entries[] = self::entry('codes', null, (string) $left, $now['codes']);
        }
        if ($now['email'] !== null && $now['email'] !== $own['email']) {
            $entries[] = self::entry('email', null, $user->email, $user->email_confirmed_at?->toIso8601String());
        }
        if ($now['pgp'] !== null && $now['pgp'] !== $own['pgp']) {
            $entries[] = self::entry('pgp', null, $user->pgpKeyFacts()?->fingerprint, $this->keyStoredAt($user));
        }
        foreach ($user->tokens()->whereNotIn('id', $own['tokens'])->orderBy('id')->get() as $token) {
            $entries[] = self::entry('token', (int) $token->id, (string) $token->name, $token->created_at?->toIso8601String(), $token->last_used_at?->toIso8601String());
        }

        return $entries;
    }

    /**
     * Is $action one that answers the review, or replaces or removes something the account has? Setting up what the
     * account has not yet (the second factor it must have) is not.
     */
    public function guards(User $user, SecurityAction $action): bool
    {
        $guarded = match ($action) {
            SecurityAction::SignInReview, SecurityAction::RemovePasskey, SecurityAction::LinkIdentity => true,
            // Setting an app up again replaces the one there is.
            SecurityAction::SetupTotp, SecurityAction::RemoveTotp => $user->two_factor_confirmed_at !== null,
            SecurityAction::ChangePassword => $user->password !== null,
            SecurityAction::RegenerateRecoveryCodes => $this->codesMadeAt($user) !== null,
            SecurityAction::ChangeEmail => $user->email !== null && $user->email_confirmed_at !== null,
            SecurityAction::PgpKey => $user->pgp_public_key !== null || $user->mail_held_at !== null,
            default => false,
        };

        // While it is open, also with nothing left to check: what is the account's own stays protected.
        return $guarded && $this->own($user) !== null;
    }

    /** May $session remove what the account has where no proof is asked (an API token)? */
    public function allows(User $user, Session $session): bool
    {
        return $this->own($user) === null || $this->mayAnswer($user, $session);
    }

    /**
     * The kinds of proof that count for a guarded $action: none for a session that may not answer, otherwise only the
     * account's own factors. An account without any second factor answers with the password the recovery set.
     *
     * @param  list<ProofKind>  $offered  what the account could confirm with otherwise
     * @return list<ProofKind>
     */
    public function kinds(User $user, SecurityAction $action, ?Session $session, array $offered): array
    {
        if ($session === null || ! $this->mayAnswer($user, $session)) {
            return [];
        }
        $noFactor = $user->two_factor_confirmed_at === null && ! $user->passkeys()->exists();
        if ($action === SecurityAction::SignInReview && $noFactor && $this->ownsPassword($user)) {
            return [ProofKind::PasswordBootstrap];
        }

        return array_values(array_filter($offered, fn (ProofKind $kind) => match ($kind) {
            ProofKind::Passkey => $user->passkeys()->whereIn('id', $this->own($user)['passkeys'] ?? [])->exists(),
            ProofKind::Totp => $this->ownsTotp($user),
            default => false,
        }));
    }

    /** Did this session sign in with exactly one of the account's own ways? */
    public function mayAnswer(User $user, Session $session): bool
    {
        $own = $this->own($user);
        $context = SessionAuthContext::of($session, $user);
        if ($own === null || $context === null || $context->recalled) {
            return false;
        }

        return match ($context->method) {
            LoginMethod::Password => $this->ownsPassword($user),
            LoginMethod::Passkey => $context->passkeyId !== null && $this->owns($user, $context->passkeyId),
            default => $context->identityId !== null && in_array($context->identityId, $own['identities'], true)
                && $user->identities()->whereKey($context->identityId)->where('method', $context->method->value)->exists(),
        };
    }

    /**
     * The kinds of the account's own ways, to say what to sign in with.
     *
     * @return list<string>
     */
    public function ownWays(User $user): array
    {
        $own = $this->own($user);
        if ($own === null) {
            return [];
        }
        $ways = $this->ownsPassword($user) ? [LoginMethod::Password->value] : [];
        if ($user->passkeys()->whereIn('id', $own['passkeys'])->exists()) {
            $ways[] = LoginMethod::Passkey->value;
        }
        foreach ($user->identities()->whereIn('id', $own['identities'])->pluck('method') as $method) {
            $ways[] = (string) $method;
        }

        return array_values(array_unique($ways));
    }

    /** Is passkey $id one of the account's own? */
    public function owns(User $user, int $id): bool
    {
        return in_array($id, $this->own($user)['passkeys'] ?? [], true);
    }

    /**
     * Something was just set up or changed by $session: it is the account's own if that session may answer, and to be
     * looked at otherwise. $value is the id (passkey, token) or the address or armored key.
     */
    public function adopt(User $user, Session $session, string $kind, int|string|null $value = null): void
    {
        if ($this->mayAnswer($user, $session)) {
            $this->claim($user, $kind, $value);
        }
    }

    /** As adopt(), for what only a session that may answer could have done, or the redemption itself. */
    public function claim(User $user, string $kind, int|string|null $value = null): void
    {
        $own = $this->own($user);
        if ($own === null) {
            return;
        }
        match ($kind) {
            'passkey' => $own['passkeys'][] = (int) $value,
            'identity' => $own['identities'][] = (int) $value,
            'token' => $own['tokens'][] = (int) $value,
            'email' => $own['email'] = self::addressMark((string) $value),
            'pgp' => $own['pgp'] = hash('sha256', (string) $value),
            'totp', 'password', 'codes' => $own[$kind] = $this->snapshot($user)[$kind],
            default => throw new LogicException('unknown kind '.$kind),
        };
        $this->store($user, $own);
    }

    /** A sign-in through a linked identity has happened. */
    public function used(User $user, LoginMethod $method, ?string $providerKey = null): void
    {
        $this->db->table('identities')->where('user_id', $user->getKey())->where('method', $method->value)
            ->when($providerKey !== null, fn ($query) => $query->where('provider_key', $providerKey))
            ->update(['last_used_at' => now()]);
    }

    /** @return Marks|null */
    private function own(User $user): ?array
    {
        return $user->sign_in_review;
    }

    /** @param  Marks|null  $own */
    private function store(User $user, ?array $own): void
    {
        $user->forceFill(['sign_in_review' => $own])->save();
    }

    /** @return Entry */
    private static function entry(string $kind, ?int $id, ?string $name, ?string $createdAt, ?string $lastUsedAt = null, ?string $method = null): array
    {
        return ['kind' => $kind, 'id' => $id, 'method' => $method, 'name' => $name, 'created_at' => $createdAt, 'last_used_at' => $lastUsedAt];
    }

    private static function addressMark(string $address): string
    {
        return hash('sha256', mb_strtolower(trim($address)));
    }

    private function ownsPassword(User $user): bool
    {
        $mark = $this->own($user)['password'] ?? null;

        return $mark !== null && $mark === $this->snapshot($user)['password'];
    }

    private function ownsTotp(User $user): bool
    {
        $mark = $this->own($user)['totp'] ?? null;

        return $mark !== null && $mark === $user->two_factor_confirmed_at?->toIso8601String();
    }

    private function codesMadeAt(User $user): ?string
    {
        $made = $this->db->table('recovery_codes')->where('user_id', $user->getKey())->max('created_at');

        return $made === null ? null : CarbonImmutable::parse((string) $made)->toIso8601String();
    }

    /** When the key was last stored, from the log; null once the log no longer holds it. */
    private function keyStoredAt(User $user): ?string
    {
        $entry = AuditEntry::query()->where('action', AuditAction::PgpKeySet->value)
            ->where('subject_type', 'user')->where('subject_id', $user->getKey())->orderByDesc('id')->first();

        return $entry?->occurred_at->toIso8601String();
    }

    /** @return Collection<int, Identity> */
    private function linked(User $user): Collection
    {
        return $user->identities()->whereNotIn('method', [LoginMethod::Password->value, LoginMethod::Passkey->value])
            ->orderBy('id')->get()->toBase();
    }
}
