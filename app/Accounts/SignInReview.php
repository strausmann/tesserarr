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
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

/**
 * What a recovery leaves in place (ADR-0037): the passkeys, the authenticator
 * app and the linked sign-ins, and the confirmed address and PGP key that
 * recovery mail goes to. Nothing is removed for the person; the account page
 * lists what was there before the recovery until they remove or change it, or
 * say that they know all of it.
 *
 * The identities of the password and of passkeys only record how the account
 * began and are not ways of their own.
 *
 * @phpstan-type Snapshot array{passkeys: list<int>, identities: list<int>, totp: string|null, email: string|null, pgp: string|null}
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
        ];
    }

    /** How many entries the account has that a recovery link does not remove. */
    public function count(User $user): int
    {
        $now = $this->snapshot($user);

        return count($now['passkeys']) + count($now['identities'])
            + count(array_filter([$now['totp'], $now['email'], $now['pgp']], fn (?string $one) => $one !== null));
    }

    /** @param Snapshot $snapshot */
    public function ask(User $user, array $snapshot): void
    {
        $nothing = $snapshot['passkeys'] === [] && $snapshot['identities'] === []
            && $snapshot['totp'] === null && $snapshot['email'] === null && $snapshot['pgp'] === null;
        $user->forceFill(['sign_in_review' => $nothing ? null : $snapshot])->save();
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
