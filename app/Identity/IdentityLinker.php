<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Accounts\SignInReview;
use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Concurrency\ConcurrencyBarrier;
use App\Identity\Oidc\OidcProvider;
use App\Mfa\ConfirmationProof;
use App\Mfa\LiveSession;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Binds an identity (IdentityClaim) to an account. The one place that
 * creates rows in identities; tasks 13 to 15 use it for their sign-ins,
 * task 16 adds the account holder's own linking.
 *
 * The provider's address goes to identities.email, never to the account
 * address. The unique index on (method, provider_key, subject) decides when
 * two requests bind the same identity at once: the second fails with
 * UniqueConstraintViolationException, which the caller handles.
 *
 * Task 16: link() and unlink() are the account holder's own way to add and
 * remove a sign-in method. link() uses a LinkIntent up, binds instead of
 * signing in and names no other account when the subject is taken; unlink()
 * goes through LoginMethodGuard, so one method always stays.
 */
final class IdentityLinker
{
    /** How many characters of the subject's SHA-256 the audit entry carries. */
    private const SUB_HASH_LENGTH = 16;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
        private readonly LoginMethodGuard $guard,
        private readonly ConcurrencyBarrier $barrier,
    ) {}

    /** $why is named in the caller's audit entry (invitation.redeem, and the sign-ins of tasks 13 to 16). */
    public function attach(User $user, IdentityClaim $claim, AttachReason $why): Identity
    {
        return Identity::query()->create([
            'user_id' => $user->getKey(),
            'method' => $claim->method->value,
            'provider_key' => $claim->providerKey,
            'subject' => $claim->subject,
            'email' => $claim->email,
            // Auto-linked (task 13): the account's own second factor must follow.
            'requires_own_factor' => $why === AttachReason::AutoLinked,
        ]);
    }

    /** The identity that $claim names, when one exists. */
    public function find(IdentityClaim $claim): ?Identity
    {
        return Identity::query()
            ->where('method', $claim->method->value)
            ->where('provider_key', $claim->providerKey)
            ->where('subject', $claim->subject)
            ->first();
    }

    /**
     * Uses the intent up: at most once, only while it is not expired, only for
     * its own account. A caller that wraps link() in a transaction of its own
     * consumes first, outside of it, so a refusal inside cannot roll the
     * consumption back.
     *
     * @throws LinkRefused NO_INTENT
     */
    public function consume(User $user, LinkIntent $intent): void
    {
        $used = $this->db->table('link_intents')
            ->where('id', $intent->getKey())
            ->where('user_id', $user->getKey())
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->update(['used_at' => now()]);
        if ($used !== 1) {
            throw new LinkRefused(LinkRefused::NO_INTENT);
        }
    }

    /**
     * Binds $claim to $user for the one intent $intent, which is used up here
     * (at most once, five minutes) unless the caller did that already with
     * consume(). The callback must come from the method and the provider the
     * intent names; the subject must not belong to an account already (not
     * even this one: LinkRefused::TAKEN names nobody), and the account has
     * one identity per provider.
     *
     * The intent is used up before anything is compared: a callback that
     * does not fit is the end of it, a new link asks for a new confirmation.
     *
     * @throws LinkRefused
     */
    public function link(User $user, LinkIntent $intent, IdentityClaim $claim, bool $consumed = false): Identity
    {
        if (! $consumed) {
            $this->consume($user, $intent);
        }
        if (! $this->fits($intent, $claim)) {
            throw new LinkRefused(LinkRefused::MISMATCH);
        }

        try {
            return $this->db->transaction(function () use ($user, $claim): Identity {
                // The account row serialises two links of one account: one identity per provider. It comes BEFORE the lock
                // of the guard: an operator who writes a setting holds a key-share lock on his own row (the foreign key
                // updated_by) and then waits for the guard exclusively, so a link of his own account must not hold the
                // guard shared while it waits for that row (Codex, #276).
                User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
                LiveSession::lockAccount($user);
                // Plex and the header sign-in have no provider row to serialise with an operator who switches them off:
                // the shared lock of the guard does, and the switch is read again under it (#222).
                if (in_array($claim->method, [LoginMethod::Plex, LoginMethod::Header], true) && ! $this->guard->enterMethod($claim->method)) {
                    throw new LinkRefused(LinkRefused::UNAVAILABLE);
                }
                if ($this->find($claim) !== null) {
                    throw new LinkRefused(LinkRefused::TAKEN);
                }
                $own = Identity::query()->where('user_id', $user->getKey())
                    ->where('method', $claim->method->value)->where('provider_key', $claim->providerKey)->exists();
                if ($own) {
                    throw new LinkRefused(LinkRefused::PROVIDER_TAKEN);
                }
                // Two accounts that bind one subject at once both miss the lookup; the unique index decides below.
                $this->barrier->reached('identity.link');
                $identity = $this->attach($user, $claim, AttachReason::Linked);
                $this->audit->record(AuditAction::IdentityLinked, Actor::user($user), $user, self::context($identity));
                // While a review is open only a session that may answer it gets to link (SignInReview::guards).
                app(SignInReview::class)->claim($user, 'identity', (int) $identity->getKey());

                return $identity;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new LinkRefused(LinkRefused::TAKEN, $e);
        }
    }

    /**
     * Lets one identity of $user go, with a fresh proof of a second factor,
     * and keeps one sign-in method (LoginMethodGuard). The proof is checked
     * here as well as by the route: whoever calls this proves it.
     *
     * @throws LinkRefused NO_INTENT without a usable proof, NOT_OWN for an identity of another account
     * @throws LastLoginMethodProtected
     */
    public function unlink(User $user, ConfirmationProof $proof, Identity $identity): void
    {
        LinkIntentService::assertProof($user, $proof);
        if ((int) $identity->user_id !== (int) $user->getKey()) {
            throw new LinkRefused(LinkRefused::NOT_OWN);
        }

        $this->guard->assertKeepsOne($user, function () use ($user, $identity): void {
            $gone = Identity::query()->whereKey($identity->getKey())->where('user_id', $user->getKey())->delete();
            if ($gone !== 1) {
                throw new LinkRefused(LinkRefused::NOT_OWN);
            }
            $this->audit->record(AuditAction::IdentityUnlinked, Actor::user($user), $user, self::context($identity));
        });
    }

    /** Does the claim come from the method and the provider the intent names? */
    private function fits(LinkIntent $intent, IdentityClaim $claim): bool
    {
        if ($claim->method->value !== $intent->target_method) {
            return false;
        }

        return match ($claim->method) {
            LoginMethod::Oidc => $intent->target_provider_id !== null && $claim->providerKey === OidcProvider::KEY_PREFIX.$intent->target_provider_id,
            // Plex has one provider; the header is namespaced by its subject header (`header:<name>`).
            LoginMethod::Plex => $intent->target_provider_id === null && $claim->providerKey === 'plex',
            LoginMethod::Header => $intent->target_provider_id === null && str_starts_with($claim->providerKey, 'header:'),
            default => false,
        };
    }

    /**
     * What the audit entry says of an identity: the method, the provider id
     * and the first characters of the SHA-256 of the subject. Never the subject.
     *
     * @return array{method: string, provider: int|null, sub_sha256: string}
     */
    private static function context(Identity $identity): array
    {
        return [
            'method' => $identity->method,
            'provider' => OidcProvider::idOf($identity->provider_key),
            'sub_sha256' => substr(hash('sha256', $identity->subject), 0, self::SUB_HASH_LENGTH),
        ];
    }
}
