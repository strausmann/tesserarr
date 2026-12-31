<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Authorization\Permission;
use App\Concurrency\ConcurrencyBarrier;
use App\Identity\AttachReason;
use App\Identity\DisabledSignIns;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LinkIntent;
use App\Identity\LinkRefused;
use App\Identity\LoginMethod;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Mail\IdentityAutoLinkedMail;
use App\Mail\OutgoingMail;
use App\Mfa\AmrEvaluator;
use App\Mfa\MfaPolicy;
use App\Models\User;
use App\Privacy\EmailConfirmation;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Turns the verified ID token of an OIDC sign-in into an account (task 13).
 *
 * The identity is (provider, `sub`): `oidc:<provider id>` and the subject,
 * so the same `sub` at two providers is two identities. In order:
 *
 * 1. Redeeming an invitation (the flow carries it): InvitationService::redeem.
 * 2. The identity exists: its account, unless it is locked.
 * 3. Auto-link (Spec 16.17 a, the limits of the orchestrator's ruling,
 *    confirmed by the operator 24.11.2026), all of them, else no account:
 *    - the provider has `auto_link_by_verified_email` on;
 *    - the ID token says `email_verified: true` (a JSON boolean; the string
 *      "true" is not enough) and has an `email`. Both only from the ID
 *      token: the userinfo endpoint is never asked;
 *    - exactly one account has that address as its **confirmed** account
 *      address (blind index); a provider address on other identities does
 *      not count;
 *    - the account is not locked, holds no administrative permission (from
 *      any role), and has a second factor of its own. The identity is marked
 *      `requires_own_factor`: every sign-in through it needs that factor,
 *      whatever `mfa_trust` says, until a session proved it
 *      (OidcSignInResult::pendingIdentityId, EnsureMfaSatisfied). Until then
 *      a sign-in through it is refused once the account has lost that
 *      factor (result(), task review I1);
 *    - the account has no identity at this provider with another `sub`
 *      (refused and logged as a conflict: a re-assigned address or a
 *      takeover attempt; never overwritten).
 *    Each auto-link is logged with the provider id and mailed to the
 *    confirmed address (queued encrypted). The account address is never written.
 *
 * Two first sign-ins of one identity at the same moment (Go audit #5.3):
 * the account row is locked, and the one that comes second finds the
 * identity the first made (or loses on the unique index) and signs in as
 * that account.
 */
final class OidcSignIn
{
    public function __construct(
        private readonly IdentityLinker $linker,
        private readonly InvitationService $invitations,
        private readonly EmailConfirmation $emails,
        private readonly MfaPolicy $mfa,
        private readonly AmrEvaluator $amr,
        private readonly AuditLogger $audit,
        private readonly ConcurrencyBarrier $barrier,
        private readonly ConnectionInterface $db,
        private readonly DisabledSignIns $disabled,
    ) {}

    /** @param  array<string, mixed>  $claims  the verified ID token */
    public function complete(OidcProvider $provider, array $claims, OidcFlow $flow, string $ip): OidcSignInResult
    {
        $claim = $this->claimOf($provider, $claims);

        if ($flow->intent === OidcFlow::REDEEM) {
            // As in autoLink(): the token is verified, the identity is not made yet.
            $this->barrier->reached('identity.create');

            try {
                // A locked account is never signed in, also not when the
                // redemption adopts its identity (task review M1): refused
                // inside the transaction, so the redemption is not recorded.
                $redeemed = $this->db->transaction(fn () => $this->whileProviderUnchanged(
                    $provider,
                    function () use ($flow, $claim, $ip) {
                        $redeemed = $this->invitations->redeem((string) $flow->invitation, $claim, $ip, $flow->factorAcknowledged);
                        $this->unlocked($redeemed->user);

                        return $redeemed;
                    },
                ));
            } catch (InvitationNotRedeemable $e) {
                throw new OidcSignInFailed(OidcSignInFailed::INVITATION, $e);
            }

            // The identity may exist already (adopted by the redemption): its
            // pending own factor (auto-link) carries over to this session.
            return $this->result($provider, $redeemed->user, $claim, $claims, false, $this->linker->find($claim));
        }

        $identity = $this->linker->find($claim);
        if ($identity !== null) {
            return $this->result($provider, $this->unlocked($this->allowed($identity)->user), $claim, $claims, false, $identity);
        }

        return $this->autoLink($provider, $claim, $claims);
    }

    /** The identity, unless a recovery switched it off. */
    private function allowed(Identity $identity): Identity
    {
        if ($this->disabled->identity($identity)) {
            throw new OidcSignInFailed(OidcSignInFailed::DISABLED);
        }

        return $identity;
    }

    /**
     * Binds the identity of the verified ID token to $user for the intent
     * the account holder confirmed (task 16): nobody is signed in, no
     * account is found or made, no marker for a first factor is written.
     * Under the same hold on the provider as a first sign-in
     * (whileProviderUnchanged).
     *
     * @param  array<string, mixed>  $claims  the verified ID token
     *
     * @throws LinkRefused
     */
    public function link(OidcProvider $provider, array $claims, User $user, LinkIntent $intent): Identity
    {
        $claim = $this->claimOf($provider, $claims);
        // Used up in a statement of its own: a refusal below rolls back the outer transaction, not the use.
        $this->linker->consume($user, $intent);

        return $this->db->transaction(fn (): Identity => $this->whileProviderUnchanged(
            $provider,
            fn (): Identity => $this->linker->link($user, $intent, $claim, consumed: true),
        ));
    }

    /**
     * Runs $bind (which makes an identity of $provider) only while the
     * provider still has the issuer and client this token was verified
     * against, holding its row (FOR SHARE) until the transaction ends.
     * OidcProviderController locks the row FOR UPDATE before it changes
     * issuer or client: of an identity and such a change, exactly one comes
     * first, and the other sees it (Codex review).
     *
     * @template T
     *
     * @param  callable(): T  $bind
     * @return T
     */
    private function whileProviderUnchanged(OidcProvider $provider, callable $bind): mixed
    {
        $row = $this->db->table('oidc_providers')->where('id', $provider->getKey())->sharedLock()->first(['issuer', 'client_id', 'enabled']);
        if ($row === null || $row->issuer !== $provider->issuer || $row->client_id !== $provider->client_id || $row->enabled !== true) {
            throw new OidcSignInFailed(OidcSignInFailed::PROVIDER_CHANGED);
        }

        return $bind();
    }

    /** @param  array<string, mixed>  $claims */
    public function claimOf(OidcProvider $provider, array $claims): IdentityClaim
    {
        $sub = $claims['sub'] ?? null;
        if (! is_string($sub) || $sub === '' || strlen($sub) > 255) {
            throw new OidcSignInFailed(OidcSignInFailed::TOKEN);
        }
        $email = is_string($claims['email'] ?? null) && strlen($claims['email']) <= 320 ? $claims['email'] : null;
        $username = is_string($claims['preferred_username'] ?? null) ? $claims['preferred_username'] : null;
        $name = is_string($claims['name'] ?? null) ? $claims['name'] : null;

        return new IdentityClaim(
            LoginMethod::Oidc,
            $provider->key(),
            $sub,
            $username,
            $email,
            $name,
            $this->amr->evaluate($claims, $provider->max_age, CarbonImmutable::now()),
        );
    }

    /** @param  array<string, mixed>  $claims */
    private function autoLink(OidcProvider $provider, IdentityClaim $claim, array $claims): OidcSignInResult
    {
        $candidate = $this->autoLinkCandidate($provider, $claim, $claims);
        if ($candidate === null) {
            throw new OidcSignInFailed(OidcSignInFailed::NO_ACCOUNT);
        }

        // Both sides of a race wait here before either has the account row.
        $this->barrier->reached('identity.create');

        try {
            [$user, $identity, $linked] = $this->db->transaction(fn (): array => $this->whileProviderUnchanged($provider, function () use ($provider, $claim, $candidate): array {
                $user = User::query()->whereKey($candidate->getKey())->lockForUpdate()->firstOrFail();
                $existing = $this->linker->find($claim);
                if ($existing !== null) {
                    // Made by a parallel first sign-in of the same identity.
                    return [$this->allowed($existing)->user, $existing, false];
                }
                // The eligibility again, under the lock: address, roles, lock
                // and factors may have changed since the candidate was chosen.
                if (! $this->eligible($user, $claim)) {
                    return [null, null, null];
                }
                if ($this->otherSubject($user, $provider)) {
                    return [null, null, false];
                }

                return [$user, $this->linker->attach($user, $claim, AttachReason::AutoLinked), true];
            }));
        } catch (UniqueConstraintViolationException) {
            $existing = $this->linker->find($claim);
            if ($existing === null) {
                throw new OidcSignInFailed(OidcSignInFailed::NO_ACCOUNT);
            }

            return $this->result($provider, $this->unlocked($this->allowed($existing)->user), $claim, $claims, false, $existing);
        }

        if ($linked === null) {
            throw new OidcSignInFailed(OidcSignInFailed::NO_ACCOUNT);
        }
        if ($user === null || $identity === null) {
            $this->audit->record(AuditAction::IdentityAutoLinkConflict, Actor::guest(), $candidate, ['provider' => (int) $provider->getKey()], AuditOutcome::Denied);
            throw new OidcSignInFailed(OidcSignInFailed::CONFLICT);
        }
        if (! $linked) {
            return $this->result($provider, $this->unlocked($user), $claim, $claims, false, $identity);
        }

        $this->audit->record(AuditAction::IdentityAutoLinked, Actor::guest(), $user, ['provider' => (int) $provider->getKey()]);
        $address = $user->confirmedEmail();
        if ($address !== null) {
            app(OutgoingMail::class)->queue($address, $user->locale, (new IdentityAutoLinkedMail($user->username, $provider->display_name, $user->pgp_public_key))->forAccount($user->id));
        }

        return $this->result($provider, $user, $claim, $claims, true, $identity);
    }

    /**
     * The account the identity may be bound to automatically, or null.
     *
     * @param  array<string, mixed>  $claims
     */
    private function autoLinkCandidate(OidcProvider $provider, IdentityClaim $claim, array $claims): ?User
    {
        if (! $provider->auto_link_by_verified_email || ($claims['email_verified'] ?? null) !== true || $claim->email === null) {
            return null;
        }
        $user = $this->emails->confirmedOwnerOf($claim->email);

        return $user !== null && $this->eligible($user, $claim) ? $user : null;
    }

    /** The limits of auto-link on the account itself (the address is the claim's confirmed one). */
    private function eligible(User $user, IdentityClaim $claim): bool
    {
        return $claim->email !== null
            && $this->emails->confirmedOwnerOf($claim->email)?->is($user) === true
            && $user->locked_at === null
            && ! $this->administrative($user)
            && $this->mfa->hasSecondFactor($user);
    }

    private function administrative(User $user): bool
    {
        return array_intersect(
            array_map(fn (Permission $p) => $p->value, Permission::administrative()),
            array_map(fn (Permission $p) => $p->value, $user->grantedPermissions()),
        ) !== [];
    }

    private function otherSubject(User $user, OidcProvider $provider): bool
    {
        return Identity::query()
            ->where('user_id', $user->getKey())
            ->where('method', LoginMethod::Oidc->value)
            ->where('provider_key', $provider->key())
            ->exists();
    }

    private function unlocked(User $user): User
    {
        if ($user->locked_at !== null) {
            throw new OidcSignInFailed(OidcSignInFailed::LOCKED);
        }

        return $user;
    }

    /**
     * The sign-in of $user through $identity. An identity bound by auto-link
     * whose own factor no session has proven yet is only usable while the
     * account still has that factor (task review I1): the factor may have
     * gone since (the holder removed it, an operator reset it), and then the
     * identity would be the way to set up a new one, with nothing but control
     * of the address at the provider. Refused and logged instead; the account
     * signs in another way and sets up a factor, after which the identity
     * asks for it again.
     *
     * @param  array<string, mixed>  $claims
     */
    private function result(OidcProvider $provider, User $user, IdentityClaim $claim, array $claims, bool $autoLinked, ?Identity $identity = null): OidcSignInResult
    {
        $authTime = $claims['auth_time'] ?? null;
        $pending = $identity !== null && $identity->fresh()?->requires_own_factor === true ? (int) $identity->getKey() : null;
        if ($pending !== null && ! $this->mfa->hasSecondFactor($user->fresh() ?? $user)) {
            $this->audit->record(AuditAction::IdentityAutoLinkRefused, Actor::guest(), $user, ['provider' => (int) $provider->getKey()], AuditOutcome::Denied);
            throw new OidcSignInFailed(OidcSignInFailed::OWN_FACTOR_MISSING);
        }

        if ($identity !== null) {
            $this->disabled->used($identity);
        }

        return new OidcSignInResult($user, $autoLinked, is_int($authTime) ? $authTime : null, $claim->mfaEvidence, $pending, $identity === null ? null : (int) $identity->getKey());
    }
}
