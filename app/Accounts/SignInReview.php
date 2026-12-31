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

/**
 * What a recovery leaves in place (ADR-0037): the passkeys, the authenticator
 * app, the linked sign-ins, the password and the recovery codes, and the
 * confirmed address and PGP key that recovery mail goes to. Nothing is removed
 * for the person; the account page
 * lists what was there before the recovery until they remove or change it, or
 * say that they know all of it.
 *
 * What the recovery itself set up is the account's "own". Only a session signed
 * in with that may answer for the rest or take it away: somebody who still
 * gets in with something older cannot, and the list stays for the holder.
 *
 * The identities of the password and of passkeys only record how the account
 * began and are not ways of their own.
 *
 * @phpstan-type Snapshot array{passkeys: list<int>, identities: list<int>, totp: string|null, email: string|null, pgp: string|null, password: string|null, codes: string|null}
 * @phpstan-type Own array{passkeys: list<int>, identities: list<int>, totp: string|null, password: string|null}
 * @phpstan-type Entry array{kind: string, id: int|null, method: string|null, name: string|null, created_at: string|null, last_used_at: string|null}
 */
final class SignInReview
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * What the account has now, to be noted before a recovery adds to it.
     *
     * @param  int|null  $known  an identity the person is using right now
     * @return Snapshot
     */
    public function snapshot(User $user, ?int $known = null): array
    {
        return [
            'passkeys' => array_values($user->passkeys()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all()),
            'identities' => array_values($this->linked($user)->filter(fn (Identity $identity) => (int) $identity->id !== $known)
                ->map(fn (Identity $identity): int => (int) $identity->id)->all()),
            'totp' => $user->two_factor_confirmed_at?->toIso8601String(),
            'email' => $user->email === null ? null : $user->email_confirmed_at?->toIso8601String(),
            // A mark of the stored key, to tell a later one from it.
            'pgp' => $user->pgp_public_key === null ? null : hash('sha256', $user->pgp_public_key),
            // Since when, never anything of the password itself.
            'password' => $user->password === null ? null : ($user->password_changed_at?->toIso8601String() ?? 'unrecorded'),
            'codes' => $this->codesMadeAt($user),
        ];
    }

    /** How many entries the account has that a recovery link does not remove. */
    public function count(User $user): int
    {
        $now = $this->snapshot($user);

        return count($now['passkeys']) + count($now['identities'])
            + count(array_filter([$now['totp'], $now['email'], $now['pgp'], $now['password'], $now['codes']], fn (?string $one) => $one !== null));
    }

    /**
     * Notes what was there before a recovery; what the recovery added is the account's own.
     *
     * @param  Snapshot  $before
     */
    public function ask(User $user, array $before): void
    {
        $after = $this->snapshot($user);
        $own = [
            'passkeys' => array_values(array_diff($after['passkeys'], $before['passkeys'])),
            'identities' => array_values(array_diff($this->linked($user)->map(fn (Identity $identity): int => (int) $identity->id)->all(), $before['identities'])),
            'totp' => $after['totp'] === $before['totp'] ? null : $after['totp'],
            'password' => $after['password'] === $before['password'] ? null : $after['password'],
        ];
        $nothing = array_filter($before, fn ($one) => $one !== null && $one !== []) === [];
        $user->forceFill(['sign_in_review' => $nothing ? null : [...$before, 'own' => $own]])->save();
    }

    /** Is something still waiting for an answer? */
    public function pending(User $user): bool
    {
        return $this->entries($user) !== [];
    }

    /** Is $action one that answers for, or takes away, what a review lists? */
    public function guards(User $user, SecurityAction $action): bool
    {
        $guarded = match ($action) {
            SecurityAction::SignInReview, SecurityAction::RemovePasskey, SecurityAction::RemoveTotp,
            SecurityAction::ChangePassword, SecurityAction::LinkIdentity, SecurityAction::ChangeEmail,
            SecurityAction::PgpKey, SecurityAction::RegenerateRecoveryCodes => true,
            // A new authenticator app replaces the account's own.
            SecurityAction::SetupTotp => $this->ownsTotp($user),
            default => false,
        };

        return $guarded && $this->pending($user);
    }

    /**
     * The kinds of proof that count for a guarded $action: none for a session that signed in with something older,
     * otherwise only the account's own factors. An account without any second factor answers with the password the
     * recovery set.
     *
     * @param  list<ProofKind>  $offered  what the account could confirm with otherwise
     * @return list<ProofKind>
     */
    public function kinds(User $user, SecurityAction $action, ?Session $session, array $offered): array
    {
        if ($session === null || ! $this->mayAnswer($user, $session)) {
            return [];
        }
        $own = $this->own($user);
        $kinds = array_values(array_filter($offered, fn (ProofKind $kind) => match ($kind) {
            ProofKind::Passkey => $user->passkeys()->whereIn('id', $own['passkeys'])->exists(),
            ProofKind::Totp => $this->ownsTotp($user),
            default => false,
        }));
        $noFactor = $user->two_factor_confirmed_at === null && ! $user->passkeys()->exists();
        if ($action === SecurityAction::SignInReview && $noFactor && $this->ownsPassword($user)) {
            return [ProofKind::PasswordBootstrap];
        }

        return $kinds;
    }

    /** Did this session sign in with something the recovery set up? */
    public function mayAnswer(User $user, Session $session): bool
    {
        $context = SessionAuthContext::of($session, $user);
        if ($context === null || $context->recalled) {
            return false;
        }

        return match ($context->method) {
            LoginMethod::Password => $this->ownsPassword($user),
            LoginMethod::Passkey => $context->passkeyId !== null && $this->owns($user, $context->passkeyId),
            default => $user->identities()->whereIn('id', $this->own($user)['identities'])->where('method', $context->method->value)
                ->when($context->method === LoginMethod::Oidc, fn ($query) => $query->where('provider_key', $context->providerKey))
                ->exists(),
        };
    }

    /**
     * The kinds of way the account set up in the recovery, to say what to sign in with.
     *
     * @return list<string>
     */
    public function ownWays(User $user): array
    {
        $own = $this->own($user);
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
        return in_array($id, $this->own($user)['passkeys'], true);
    }

    /** A way set up while a review is open counts as the account's own, when its session may answer. */
    public function adopt(User $user, Session $session, string $kind, ?string $ref = null): void
    {
        $noted = $user->sign_in_review;
        if (! is_array($noted) || ! $this->mayAnswer($user, $session)) {
            return;
        }
        $now = $this->snapshot($user);
        match ($kind) {
            'passkey' => $noted['own']['passkeys'][] = (int) $ref,
            'totp' => $noted['own']['totp'] = $now['totp'],
            'password' => $noted['own']['password'] = $now['password'],
            default => null,
        };
        $user->forceFill(['sign_in_review' => $noted])->save();
    }

    /** @return Own */
    private function own(User $user): array
    {
        return $user->sign_in_review['own'] ?? ['passkeys' => [], 'identities' => [], 'totp' => null, 'password' => null];
    }

    private function ownsPassword(User $user): bool
    {
        $mark = $this->own($user)['password'];

        return $mark !== null && $mark === $this->snapshot($user)['password'];
    }

    private function ownsTotp(User $user): bool
    {
        $mark = $this->own($user)['totp'];

        return $mark !== null && $mark === $user->two_factor_confirmed_at?->toIso8601String();
    }

    private function codesMadeAt(User $user): ?string
    {
        $made = $this->db->table('recovery_codes')->where('user_id', $user->getKey())->max('created_at');

        return $made === null ? null : CarbonImmutable::parse((string) $made)->toIso8601String();
    }

    public function dismiss(User $user): void
    {
        $user->forceFill(['sign_in_review' => null])->save();
    }

    /**
     * What is left to look at: what was noted and still is as it was. A passkey,
     * a link, an address or a key set since is the person's own doing and not
     * listed.
     *
     * @return list<Entry>
     */
    public function entries(User $user): array
    {
        $noted = $user->sign_in_review;
        if (! is_array($noted)) {
            return [];
        }
        $now = $this->snapshot($user);
        $entries = [];
        foreach ($user->passkeys()->whereIn('id', $noted['passkeys'])->orderBy('id')->get() as $passkey) {
            $entries[] = self::entry('passkey', (int) $passkey->id, (string) $passkey->name, $passkey->created_at?->toIso8601String(), $passkey->last_used_at?->toIso8601String());
        }
        if ($now['totp'] !== null && $now['totp'] === $noted['totp']) {
            $entries[] = self::entry('totp', null, null, $now['totp']);
        }
        $identities = $this->linked($user)->filter(fn (Identity $identity) => in_array((int) $identity->id, $noted['identities'], true));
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
        if ($now['email'] !== null && $now['email'] === ($noted['email'] ?? null)) {
            $entries[] = self::entry('email', null, $user->email, $now['email']);
        }
        if ($now['pgp'] !== null && $now['pgp'] === ($noted['pgp'] ?? null)) {
            $entries[] = self::entry('pgp', null, $user->pgpKeyFacts()?->fingerprint, $this->keyStoredAt($user));
        }

        if ($now['password'] !== null && $now['password'] === ($noted['password'] ?? null)) {
            $entries[] = self::entry('password', null, null, $user->password_changed_at?->toIso8601String());
        }
        if ($now['codes'] !== null && $now['codes'] === ($noted['codes'] ?? null)) {
            $left = $this->db->table('recovery_codes')->where('user_id', $user->getKey())->whereNull('used_at')->count();
            $entries[] = self::entry('codes', null, (string) $left, $now['codes']);
        }

        return $entries;
    }

    /** A sign-in through a linked identity has happened. */
    public function used(User $user, LoginMethod $method, ?string $providerKey = null): void
    {
        $this->db->table('identities')->where('user_id', $user->getKey())->where('method', $method->value)
            ->when($providerKey !== null, fn ($query) => $query->where('provider_key', $providerKey))
            ->update(['last_used_at' => now()]);
    }

    /** @return Entry */
    private static function entry(string $kind, ?int $id, ?string $name, ?string $createdAt, ?string $lastUsedAt = null, ?string $method = null): array
    {
        return ['kind' => $kind, 'id' => $id, 'method' => $method, 'name' => $name, 'created_at' => $createdAt, 'last_used_at' => $lastUsedAt];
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
