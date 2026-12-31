<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use App\Accounts\AccountContainment;
use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Authorization\Permission;
use App\Authorization\PrivilegeEscalation;
use App\Authorization\RoleGuard;
use App\Authorization\Roles;
use App\Concurrency\ConcurrencyBarrier;
use App\Identity\AttachReason;
use App\Identity\DisabledSignIns;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\NameForm;
use App\Identity\Rules\Username;
use App\Identity\UsernameDeriver;
use App\Identity\Usernames;
use App\Mfa\LiveSession;
use App\Mfa\MfaPolicy;
use App\Models\User;
use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;
use App\Tokens\TokenRevoker;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Spatie\Permission\Models\Role;

/**
 * Invitations (Spec 9.1, 9.3): issue, revoke, show, redeem.
 *
 * - The token is 32 random bytes, base64url; only its SHA-256 is stored. The
 *   link names it in the fragment (/invite#<token>).
 * - Issuing needs `invitations.create`, a recovery invitation also
 *   `users.manage` and every permission the account holds (a recovery
 *   invitation is a way into that account). Revoking needs
 *   `invitations.revoke`. The permissions are read under the locks of
 *   RoleGuard, inside the transaction of the change.
 * - Redemption with an identity a sign-in method brings (redeem) uses the
 *   invitation up with the one conditional UPDATE of InvitationStore and
 *   makes the account and its identity in the same savepoint. Password and
 *   passkey (task 11) redeem in two steps: reserve() holds the invitation for
 *   one session, complete() uses it up and stores the first factor in the
 *   same savepoint, so a redemption that never chose a factor leaves no
 *   account. The setup code of the first run is an invitation of kind
 *   `setup` and makes the first operator, only while there is none. When the same identity redeems two invitations at once, the
 *   second savepoint fails on the unique index of identities; it is rolled
 *   back, so its invitation stays unused, and the existing account is
 *   signed in (Go audit #5.3, K18).
 */
final class InvitationService
{
    public const NOTE_MAX = 100;

    /**
     * A recovery invitation opens an existing account, an operator's
     * included. It is meant to be handed to its owner at once, so it is
     * short-lived: one day unless asked otherwise, three days at most
     * (Spec 9.3 names no value; the general setting is for access
     * invitations).
     */
    public const RECOVERY_DEFAULT_HOURS = 24;

    public const RECOVERY_MAX_HOURS = 72;

    /** Attempts when two new accounts derive the same username at once. */
    private const USERNAME_ATTEMPTS = 3;

    /** How long a redemption may take to choose its first factor (task 11). */
    public const RESERVATION_MINUTES = 10;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly InvitationStore $store,
        private readonly RoleGuard $guard,
        private readonly AuditLogger $audit,
        private readonly IdentityLinker $linker,
        private readonly UsernameDeriver $usernames,
        private readonly SettingsRegistry $settings,
        private readonly OpenLinks $links,
        private readonly RecoveryNotice $notice,
        private readonly RecoveryUsedNotice $usedNotice,
        private readonly TokenRevoker $tokens,
        private readonly AccountContainment $containment,
        private readonly ConcurrencyBarrier $barrier,
        private readonly MfaPolicy $mfa,
        private readonly LoginMethodGuard $loginMethods,
    ) {}

    /**
     * @param  CarbonInterval|null  $ttl  how long it stays valid; the instance default (7 days) when null
     *
     * @throws PrivilegeEscalation when $by may not issue it
     * @throws InvalidInvitationRequest for a recovery invitation without account, an access invitation with one, a too long recovery invitation or a bad note
     */
    public function issue(Actor $by, InvitationKind $kind = InvitationKind::Access, ?User $forUser = null, ?CarbonInterval $ttl = null, ?string $note = null): IssuedInvitation
    {
        // A setup code comes from SetupCode only (the first run), never from an account.
        if ($kind === InvitationKind::Setup || ($kind === InvitationKind::Recovery) !== ($forUser !== null)) {
            // A recovery invitation names its account, an access invitation none.
            throw new InvalidInvitationRequest(InvalidInvitationRequest::KIND);
        }
        if ($kind === InvitationKind::Recovery) {
            $ttl ??= CarbonInterval::hours(self::RECOVERY_DEFAULT_HOURS);
            if (CarbonImmutable::now()->add($ttl)->gt(CarbonImmutable::now()->addHours(self::RECOVERY_MAX_HOURS))) {
                throw new InvalidInvitationRequest(InvalidInvitationRequest::DAYS);
            }
        }
        $ttl ??= CarbonInterval::days((int) $this->settings->value(SettingKey::InvitationDays));
        $note = self::note($note);

        $plain = self::newToken();
        $context = ['kind' => $kind->value, 'expires_at' => null];

        // No recovery link for the own account (that is the own account page, with a fresh second factor), and none
        // through an API access, which can give no second factor at all (ADR-0030).
        if ($forUser !== null && ($by->type === Actor::TOKEN || ($by->type === Actor::USER && $by->id === (int) $forUser->getKey()))) {
            $this->audit->record(AuditAction::InvitationIssued, $by, $forUser, $context, AuditOutcome::Denied);

            throw new InvalidInvitationRequest(InvalidInvitationRequest::USER);
        }

        try {
            $invitation = $this->db->transaction(function () use ($by, $kind, $forUser, $ttl, $note, $plain, &$context): Invitation {
                if ($forUser !== null) {
                    // One recovery link for an account at a time: with none open there is no row to lock.
                    $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['recovery-link:'.$forUser->getKey()]);
                    // The links before the accounts (ADR-0025): the older ones end with the new one.
                    $this->links->hold($this->links->recoveryFor((int) $forUser->getKey()));
                }
                // The issuer for update at once: a lock or a recovery of it either finished, and is seen below, or waits
                // and then revokes this link (ADR-0030).
                $this->guard->lockAccounts($by->user === null ? [] : [$by->user], [$forUser]);
                LiveSession::lockAccount($by->user);
                if ($by->type === Actor::TOKEN && ! $this->db->table('personal_access_tokens')->where('id', (int) $by->label)->sharedLock()->exists()) {
                    // Revoked while this request waited. Held until the link is committed, so that revoking the
                    // access with its invitations waits for this one (ADR-0030).
                    throw new PrivilegeEscalation([Permission::InvitationsCreate]);
                }
                $needed = $kind === InvitationKind::Recovery
                    ? [Permission::InvitationsCreate, Permission::UsersManage]
                    : [Permission::InvitationsCreate];
                $this->assertIssuerStands($by, $needed);
                $this->assertMay($by, $needed);
                if ($forUser !== null && ! $this->db->table('users')->where('id', $forUser->getKey())->exists()) {
                    // Removed while this request waited for its lock (ADR-0025): there is nothing to recover.
                    throw new InvalidInvitationRequest(InvalidInvitationRequest::KIND);
                }
                if ($forUser !== null) {
                    // A way into the account: only for who could give it every permission it holds.
                    $this->assertMayRecover($by, $forUser);
                } else {
                    // The new account gets the built-in role `user`: only for who holds its permissions
                    // (Spec 9.4, nobody gives what they do not have).
                    $this->guard->assertCanGrant($by, Roles::permissionsOf(Roles::USER));
                }

                $invitation = new Invitation;
                $invitation->forceFill([
                    'token_hash' => Invitation::hashOf($plain),
                    'kind' => $kind,
                    'for_user_id' => $forUser?->getKey(),
                    'note' => $note,
                    'created_by_actor' => ['type' => $by->type, 'id' => $by->id, 'label' => $by->label],
                    'expires_at' => CarbonImmutable::now()->add($ttl),
                ])->save();

                $context['expires_at'] = $invitation->expires_at->toIso8601String();
                $context['invitation'] = (int) $invitation->getKey();
                $this->audit->record(AuditAction::InvitationIssued, $by, $forUser ?? $invitation, $context);
                if ($forUser !== null) {
                    $this->links->revoke(
                        $this->links->recoveryFor((int) $forUser->getKey())->where('id', '!=', $invitation->getKey()),
                        $by,
                        'newer_recovery_link',
                    );
                    // Queued after the outermost transaction: a factor reset that fails sends nothing.
                    $this->notice->send((int) $forUser->getKey(), $by);
                }
                $this->barrier->reached('invitation.issue');

                return $invitation;
            }, 3);
        } catch (PrivilegeEscalation $refused) {
            $this->audit->record(AuditAction::InvitationIssued, $by, $forUser, $context, AuditOutcome::Denied);

            throw $refused;
        }

        return new IssuedInvitation($invitation, $plain, self::url($plain));
    }

    /**
     * @throws PrivilegeEscalation without `invitations.revoke`
     * @throws InvitationNotRevocable when it is unknown, redeemed or revoked
     */
    public function revoke(int $invitationId, Actor $by): void
    {
        $this->db->transaction(function () use ($invitationId, $by): void {
            // The invitation before the accounts, the order of a redemption and of a removal (ADR-0025).
            $this->db->table('invitations')->where('id', $invitationId)->lockForUpdate()->first(['id']);
            $this->guard->lockAccounts([], [$by->user]);
            $this->assertMay($by, [Permission::InvitationsRevoke]);

            $row = $this->db->selectOne(
                'update invitations set revoked_at = now(), updated_at = now() where id = ? and redeemed_at is null and revoked_at is null returning id, kind, for_user_id',
                [$invitationId],
            );
            if ($row === null) {
                throw new InvitationNotRevocable;
            }

            $invitation = Invitation::query()->findOrFail($invitationId);
            $this->audit->record(AuditAction::InvitationRevoked, $by, $invitation->forUser ?? $invitation, [
                'invitation' => $invitationId,
                'kind' => (string) $row->kind,
            ]);
        }, 3);
    }

    /** The open invitation behind $plainToken, for the redemption page; null for any other. */
    public function find(#[\SensitiveParameter] string $plainToken): ?Invitation
    {
        if (! self::looksLikeAToken($plainToken)) {
            return null;
        }

        return Invitation::query()->open()->where('token_hash', Invitation::hashOf($plainToken))->with('forUser')->first();
    }

    /**
     * Redeems with an identity a sign-in method brought (OIDC, Plex,
     * header; tasks 13 to 15). A new account for an access invitation, the
     * invitation's account for a recovery one. Logs identity, method, time
     * and source address.
     *
     * @param  bool  $factorAcknowledged  the person was told that the account's second factor will be asked for
     *
     * @throws InvitationNotRedeemable
     */
    public function redeem(#[\SensitiveParameter] string $plainToken, IdentityClaim $claim, string $ip, bool $factorAcknowledged = false): RedeemedInvitation
    {
        $hash = Invitation::hashOf($plainToken);

        $result = $this->db->transaction(
            fn (): RedeemedInvitation|string => $this->consumeAndAttach($hash, null, $claim, $ip, null, $factorAcknowledged),
            3,
        );

        if (is_string($result)) {
            $this->audit->record(AuditAction::InvitationRedeemed, Actor::guest(), null, [
                'reason' => $result,
                'method' => $claim->method->value,
                'provider' => $claim->providerKey,
                'ip' => $ip,
            ], AuditOutcome::Denied);

            throw new InvitationNotRedeemable($result);
        }

        return $result;
    }

    /**
     * A redeemed recovery link takes the account back (ADR-0030): every
     * session and "remember me" from before ends, its API accesses are revoked
     * and it is contained like a locked one (AccountContainment). The ways to sign in it did not set up are switched
     * off (DisabledSignIns, ADR-0037). Runs inside the redemption.
     */
    private function takeBack(User $user, IdentityClaim $claim, Identity $identity): void
    {
        $by = Actor::user($user);
        foreach ($user->tokens()->orderBy('id')->get() as $token) {
            try {
                $this->tokens->revoke($token, $by);
            } catch (ModelNotFoundException) {
                // Revoked by somebody else since it was read: nothing left to take.
            }
        }
        $this->containment->contain($user, $by, AccountContainment::RECOVERED);
        [$way, $id] = match ($claim->method) {
            LoginMethod::Password => [DisabledSignIns::PASSWORD, null],
            LoginMethod::Passkey => [DisabledSignIns::PASSKEY, (int) $user->passkeys()->max('id')],
            default => [DisabledSignIns::IDENTITY, (int) $identity->getKey()],
        };
        $proven = ! $this->mfa->hasSecondFactor($user)
            || (! $identity->requires_own_factor && $this->mfa->redemptionProves($user, $claim->method, $claim->providerKey, $claim->mfaEvidence));
        app(DisabledSignIns::class)->recovered($user, $way, $id, $proven);
    }

    /**
     * Holds the invitation for one redemption with a password or a passkey
     * (task 11) for RESERVATION_MINUTES, at most InvitationStore::MAX_RESERVATIONS
     * times, and only while nobody else holds it. For a new account the key
     * of its row is taken from the sequence now (S2): the passkey's user
     * handle is made from it before the account exists. A reservation that
     * runs out leaves a gap in the sequence and nothing else.
     *
     * @throws InvitationNotRedeemable
     */
    public function reserve(#[\SensitiveParameter] string $plainToken, string $ip): Reservation
    {
        $hash = self::looksLikeAToken($plainToken) ? Invitation::hashOf($plainToken) : null;
        $invitation = $hash === null ? null : Invitation::query()->open()->where('token_hash', $hash)->first();

        $reason = match (true) {
            $invitation === null => $hash === null ? InvitationNotRedeemable::UNKNOWN : $this->whyNot($hash),
            $invitation->kind === InvitationKind::Setup && $this->guard->activeOperators() > 0 => InvitationNotRedeemable::SETUP_CLOSED,
            default => null,
        };

        if ($reason === null) {
            $secret = self::newToken();
            $accountId = $invitation->kind === InvitationKind::Recovery
                ? $invitation->for_user_id
                : (int) $this->db->scalar("select nextval(pg_get_serial_sequence('users', 'id'))");
            $until = CarbonImmutable::now()->addMinutes(self::RESERVATION_MINUTES);

            if ($this->store->reserve($hash, hash('sha256', $secret), $invitation->kind === InvitationKind::Recovery ? null : $accountId, $until) !== null) {
                return new Reservation((int) $invitation->getKey(), $invitation->kind, $hash, $secret, $accountId, $until);
            }
            $reason = $this->whyNot($hash);
        }

        $this->audit->record(AuditAction::InvitationRedeemed, Actor::guest(), null, [
            'step' => 'reserve',
            'reason' => $reason,
            'ip' => $ip,
        ], AuditOutcome::Denied);

        throw new InvitationNotRedeemable((string) $reason);
    }

    /** Ends a reservation that cannot be finished, so that the link can be opened again at once. */
    public function release(Reservation $reservation): void
    {
        $this->store->release($reservation->tokenHash, $reservation->hash());
    }

    /**
     * Finishes a reservation (task 11): uses the invitation up with the own
     * reservation (H18: only while it runs), makes the account (with the
     * reserved key) or takes the recovery invitation's, binds the identity
     * and stores the first factor, all in one savepoint. Nothing of it stays
     * when one step fails.
     *
     * @throws InvitationNotRedeemable
     * @throws UsernameTaken the name the person chose is taken now: nothing was made, the invitation stays redeemable (#208)
     */
    public function complete(Reservation $reservation, IdentityClaim $claim, FirstFactor $factor, string $ip, bool $factorAcknowledged = false): RedeemedInvitation
    {
        try {
            $result = $this->db->transaction(
                fn (): RedeemedInvitation|string => $this->consumeAndAttach($reservation->tokenHash, $reservation->hash(), $claim, $ip, $factor, $factorAcknowledged),
                3,
            );
        } catch (UsernameTaken $taken) {
            // The transaction is gone, and with it the use of the invitation; the log names the reason, never the name.
            $this->audit->record(AuditAction::InvitationRedeemed, Actor::guest(), null, [
                'step' => 'complete',
                'reason' => UsernameTaken::REASON,
                'method' => $claim->method->value,
                'ip' => $ip,
            ], AuditOutcome::Denied);

            throw $taken;
        }

        if (is_string($result)) {
            $this->audit->record(AuditAction::InvitationRedeemed, Actor::guest(), null, [
                'step' => 'complete',
                'reason' => $result,
                'method' => $claim->method->value,
                'ip' => $ip,
            ], AuditOutcome::Denied);

            throw new InvitationNotRedeemable($result);
        }

        return $result;
    }

    /**
     * The common part of redeem and complete (D5): consume the invitation,
     * attach the identity and, for complete, store the first factor, in one
     * savepoint.
     *
     * @return RedeemedInvitation|string the result, or the reason it failed
     */
    private function consumeAndAttach(string $tokenHash, ?string $reservationHash, IdentityClaim $claim, string $ip, ?FirstFactor $factor, bool $factorAcknowledged): RedeemedInvitation|string
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->db->transaction(function () use ($tokenHash, $reservationHash, $claim, $ip, $factor, $factorAcknowledged): RedeemedInvitation|string {
                    // The links a recovery ends are locked with this one, in id order, before any account (ADR-0025).
                    $recovers = Invitation::query()->where('token_hash', $tokenHash)->value('for_user_id');
                    if ($recovers !== null) {
                        $this->links->hold($this->links->endedByLock((int) $recovers));
                    }
                    $id = $this->store->consume($tokenHash, $reservationHash);
                    if ($id === null) {
                        return $this->whyNot($tokenHash);
                    }

                    $invitation = Invitation::query()->findOrFail($id);
                    $reservedId = $this->db->table('invitations')->where('id', $id)->value('reserved_user_id');
                    $reservedId = $reservationHash !== null && $reservedId !== null ? (int) $reservedId : null;
                    $user = match ($invitation->kind) {
                        InvitationKind::Recovery => $this->recoveryTarget($invitation),
                        InvitationKind::Setup => $this->firstOperator($claim, $reservedId),
                        InvitationKind::Access => $this->accessAccount($invitation, $claim, $reservedId),
                    };

                    // Every way of redeeming ends here: without the acknowledgement or the proof, the link is not used up.
                    if ($invitation->kind === InvitationKind::Recovery && ! $factorAcknowledged && $this->mfa->hasSecondFactor($user)
                        && ! $this->mfa->redemptionProves($user, $claim->method, $claim->providerKey, $claim->mfaEvidence)) {
                        throw new RedemptionRefused(InvitationNotRedeemable::FACTOR_UNACKNOWLEDGED);
                    }

                    // Read before the redemption changes anything: the holder is told at what was theirs (ADR-0037).
                    $holder = $invitation->kind === InvitationKind::Recovery ? RecoveryHolder::of($user) : null;

                    // Password and passkey belong to the account itself: a
                    // recovery may bring one the account had before.
                    $identity = in_array($claim->method, [LoginMethod::Password, LoginMethod::Passkey], true)
                        ? ($this->linker->find($claim) ?? $this->linker->attach($user, $claim, AttachReason::Invited))
                        : $this->linker->attach($user, $claim, AttachReason::Invited);
                    $factor?->bindTo($user);

                    $this->db->table('invitations')->where('id', $id)->update([
                        'redeemed_by_user_id' => $user->getKey(),
                        'redeemed_ip' => $ip,
                    ]);
                    if ($invitation->kind === InvitationKind::Setup) {
                        // The first run is over: no other setup code makes a second operator.
                        $this->db->table('invitations')->where('kind', InvitationKind::Setup->value)->where('id', '!=', $id)
                            ->whereNull('redeemed_at')->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
                    }
                    $this->recordRedemption($user, $invitation, $identity, $claim, $ip, consumed: true);
                    if ($holder !== null) {
                        $this->takeBack($user, $claim, $identity);
                        $this->usedNotice->send($user, $holder, $identity);
                        $this->barrier->reached('recovery.taken');
                    }
                    // Password and passkey: the switch is read again under the guard's lock, after the account rows
                    // (the other methods do this in their sign-in). A method switched off meanwhile uses nothing up.
                    if ($factor !== null && ! $this->loginMethods->enterMethod($claim->method)) {
                        throw new RedemptionRefused(InvitationNotRedeemable::METHOD_OFF);
                    }

                    return new RedeemedInvitation($user, $invitation->kind);
                });
            } catch (RedemptionRefused $refused) {
                // The savepoint is gone, and with it the use of the invitation.
                return $refused->reason;
            } catch (UniqueConstraintViolationException $collision) {
                // The savepoint is gone, and with it the use of the invitation.
                $existing = $this->linker->find($claim);
                if ($existing !== null) {
                    return $this->adopt($existing, $tokenHash, $claim, $ip);
                }
                // Not the identity. A name the person chose is theirs to change: they get to pick another (#208);
                // the same name would only collide again, so it is not retried.
                if ($claim->usernameChosen && $claim->username !== null && $this->usernameTaken($claim->username)) {
                    throw new UsernameTaken;
                }
                // Two new accounts derived the same username.
                if ($attempt >= self::USERNAME_ATTEMPTS) {
                    throw $collision;
                }
            }
        }
    }

    /** Is there an account with this name (in its stored form) now? Read after the failed insert, outside its savepoint. */
    private function usernameTaken(string $username): bool
    {
        return $this->db->table('users')->where('username', Username::normalise($username))->exists();
    }

    /** The identity already belongs to an account: sign that one in, leave the invitation unused. */
    private function adopt(Identity $identity, string $tokenHash, IdentityClaim $claim, string $ip): RedeemedInvitation|string
    {
        // The rollback before let go of the links: they are locked again, before any account (ADR-0025).
        $recovers = Invitation::query()->where('token_hash', $tokenHash)->value('for_user_id');
        if ($recovers !== null) {
            $this->links->hold($this->links->endedByLock((int) $recovers));
        }
        $invitation = Invitation::query()->where('token_hash', $tokenHash)->first();
        if ($invitation === null) {
            return InvitationNotRedeemable::UNKNOWN;
        }
        // A recovery invitation is for one account; the identity of another is no way in.
        if ($invitation->kind === InvitationKind::Recovery && $invitation->for_user_id !== $identity->user_id) {
            return InvitationNotRedeemable::IDENTITY_TAKEN;
        }

        if ($invitation->kind === InvitationKind::Recovery) {
            try {
                $this->recoveryTarget($invitation);
            } catch (RedemptionRefused $refused) {
                return $refused->reason;
            }
        }

        // Any other invitation would sign the account in: not through a way that is switched off (ADR-0037).
        if ($invitation->kind !== InvitationKind::Recovery && app(DisabledSignIns::class)->identity($identity)) {
            return InvitationNotRedeemable::IDENTITY_TAKEN;
        }

        $user = $identity->user;
        // Redeeming and signing in go together: an identity the sign-in would refuse uses nothing up
        // (OidcSignIn::result, task review I1).
        if ($identity->requires_own_factor && ! $this->mfa->hasSecondFactor($user)) {
            return InvitationNotRedeemable::OWN_FACTOR_MISSING;
        }
        $holder = $invitation->kind === InvitationKind::Recovery ? RecoveryHolder::of($user) : null;
        $this->recordRedemption($user, $invitation, $identity, $claim, $ip, consumed: false);
        if ($holder !== null) {
            $this->takeBack($user, $claim, $identity);
            $this->usedNotice->send($user, $holder, $identity);
        }

        return new RedeemedInvitation($user, $invitation->kind, consumed: false);
    }

    /**
     * The account of a recovery invitation, with the check of its issue
     * made again now:
     *
     * - the account is not locked: locking an account that is suspected to
     *   be taken over must also close its recovery links;
     * - the issuer still exists, is not locked, still holds the permissions
     *   to issue it and could still give every permission the account holds
     *   now. Otherwise an old link would open an account that has gained
     *   permissions since, or one its issuer may no longer reach. An
     *   invitation from the console is not checked for its issuer (the
     *   console stands outside the accounts).
     *
     * Both accounts are locked FOR SHARE first (accounts before roles, the
     * order of RoleGuard), so a concurrent change of either waits. The
     * invitation row is already locked by the UPDATE of consume(); the
     * removal of an account (App\Accounts\AccountRemoval) locks the
     * invitations it changes before the accounts, the same order, so a
     * redemption and a removal never wait for each other in a circle
     * (tests/Concurrency/RemoveAccountRaceTest.php).
     *
     * @throws RedemptionRefused
     */
    private function recoveryTarget(Invitation $invitation): User
    {
        $target = User::query()->findOrFail($invitation->for_user_id);
        $issuer = $this->issuerOf($invitation);

        // For update: the recovery changes the account, and what it issues meanwhile waits for it. Whoever is signed in
        // in this browser is taken with the others, in id order: ending the target's API accesses checks that sign-in
        // (TokenRevoker), and its row taken later would be out of order.
        $signedIn = LiveSession::signedInAccount();
        $this->guard->lockAccounts($signedIn === null ? [$target] : [$target, $signedIn], [$issuer]);
        // Read again under the lock: a factor confirmed while this waited for it counts.
        $target->refresh();
        if ($target->isBlocked()) {
            throw new RedemptionRefused(InvitationNotRedeemable::TARGET_LOCKED);
        }
        if ($issuer === null) {
            return $target;
        }
        // Never one's own, never one of an API access (issue() makes neither since ADR-0030).
        if ($invitation->created_by_actor['type'] === Actor::TOKEN || $issuer->is($target)) {
            throw new RedemptionRefused(InvitationNotRedeemable::ISSUER_LACKS_PERMISSION);
        }

        try {
            $actor = Actor::user($issuer);
            $this->assertMayRecover($actor, $target);
        } catch (PrivilegeEscalation) {
            throw new RedemptionRefused(InvitationNotRedeemable::ISSUER_LACKS_PERMISSION);
        }

        return $target;
    }

    /**
     * The check of an access invitation, made again now: its issuer still
     * exists, is not locked, holds `invitations.create` and every permission
     * of the role the new account gets. A link of an account that was
     * locked (perhaps because it was taken over) or demoted makes no
     * account any more.
     *
     * @throws RedemptionRefused
     */
    private function assertAccessIssuerStillMay(Invitation $invitation): void
    {
        $issuer = $this->issuerOf($invitation);
        if ($issuer === null) {
            return;
        }

        $this->guard->lockAccounts([], [$issuer]);
        try {
            $actor = Actor::user($issuer);
            $this->assertMay($actor, [Permission::InvitationsCreate]);
            $this->guard->assertCanGrant($actor, Roles::permissionsOf(Roles::USER));
        } catch (PrivilegeEscalation) {
            throw new RedemptionRefused(InvitationNotRedeemable::ISSUER_LACKS_PERMISSION);
        }
    }

    /**
     * The account that issued the invitation; null for the console.
     *
     * @throws RedemptionRefused when it was an account that no longer exists
     */
    private function issuerOf(Invitation $invitation): ?User
    {
        $by = $invitation->created_by_actor;
        if ($by['type'] === Actor::CLI) {
            return null;
        }

        $issuer = in_array($by['type'], [Actor::USER, Actor::TOKEN], true) && $by['id'] !== null
            ? User::query()->find($by['id'])
            : null;
        if ($issuer === null) {
            throw new RedemptionRefused(InvitationNotRedeemable::ISSUER_LACKS_PERMISSION);
        }

        return $issuer;
    }

    /** @throws RedemptionRefused */
    private function accessAccount(Invitation $invitation, IdentityClaim $claim, ?int $reservedId): User
    {
        $this->assertAccessIssuerStillMay($invitation);

        return $this->newAccount($claim, Roles::USER, $reservedId);
    }

    /**
     * The first operator (setup code, task 11): only while there is no active
     * operator. The count runs under the advisory lock of the operators
     * (RoleGuard::OPERATORS_LOCK), held to the end of the transaction, so of
     * two setups at the same moment the second counts the first.
     *
     * @throws RedemptionRefused
     */
    private function firstOperator(IdentityClaim $claim, ?int $reservedId): User
    {
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', [RoleGuard::OPERATORS_LOCK]);
        $setup = app(SetupCode::class);
        if (! $setup->isOpen()) {
            throw new RedemptionRefused(InvitationNotRedeemable::SETUP_CLOSED);
        }

        $operator = $this->newAccount($claim, Roles::OPERATOR, $reservedId);
        $setup->complete($operator);

        return $operator;
    }

    private function newAccount(IdentityClaim $claim, string $role, ?int $id = null): User
    {
        // A name the person chose and that was validated is kept as it is
        // (Codex review: deriving would strip ".sam" or cut a 64-character
        // name, and the account could not sign in with the accepted name);
        // a name from a provider is derived to a free, valid one.
        $names = app(Usernames::class);
        $names->lock();
        $username = $claim->usernameChosen && $claim->username !== null
            ? Username::normalise($claim->username)
            : $this->usernames->derive($claim->username ?? $claim->displayName ?? $claim->email ?? '');
        // Checked again under the lock: a name that only looks like another passes the unique index.
        if ($claim->usernameChosen && $names->looksTaken($username)) {
            throw new UsernameTaken;
        }
        $this->barrier->reached('username.checked');

        $user = new User;
        $user->forceFill(array_filter([
            // The key reserved with the reservation (S2): the passkey's user handle is made from it.
            'id' => $id,
            'username' => $username,
            'display_name' => self::displayName($claim->displayName) ?? $username,
        ], fn ($value) => $value !== null))->save();
        $user->assignRole($role);

        return $user;
    }

    private function recordRedemption(User $user, Invitation $invitation, Identity $identity, IdentityClaim $claim, string $ip, bool $consumed): void
    {
        $actor = $invitation->kind === InvitationKind::Setup ? Actor::setup($user) : Actor::user($user);
        $this->audit->record(AuditAction::InvitationRedeemed, $actor, $user, [
            'invitation' => (int) $invitation->getKey(),
            'kind' => $invitation->kind->value,
            'identity' => (int) $identity->getKey(),
            'method' => $claim->method->value,
            'provider' => $claim->providerKey,
            'ip' => $ip,
            'consumed' => $consumed,
            'reason' => $consumed ? AttachReason::Invited->value : 'existing_identity',
        ]);
    }

    /** Why nothing matched: read after the UPDATE, for the log only. */
    private function whyNot(string $tokenHash): string
    {
        $row = $this->db->selectOne(
            'select redeemed_at is not null as redeemed, revoked_at is not null as revoked, expires_at <= now() as expired,
                    reserved_until is not null and reserved_until > now() as reserved, reservation_count >= ? as exhausted
             from invitations where token_hash = ?',
            [InvitationStore::MAX_RESERVATIONS, $tokenHash],
        );

        return match (true) {
            $row === null => InvitationNotRedeemable::UNKNOWN,
            (bool) $row->revoked => InvitationNotRedeemable::REVOKED,
            (bool) $row->redeemed => InvitationNotRedeemable::REDEEMED,
            (bool) $row->expired => InvitationNotRedeemable::EXPIRED,
            (bool) $row->reserved => InvitationNotRedeemable::RESERVED,
            (bool) $row->exhausted => InvitationNotRedeemable::RESERVATIONS_EXHAUSTED,
            // The own reservation ran out, or another redemption holds it.
            default => InvitationNotRedeemable::RESERVED,
        };
    }

    /**
     * May $by open $account with a recovery invitation? `invitations.create`,
     * `users.manage` and every permission the account holds (a recovery
     * invitation is a way into it). The page of the account asks this too
     * (App\Accounts\AccountActions).
     *
     * @throws PrivilegeEscalation
     */
    public function assertMayRecover(Actor $by, User $account): void
    {
        $this->assertMay($by, [Permission::InvitationsCreate, Permission::UsersManage]);
        $this->guard->lockPermissionsOf($account);
        $this->guard->assertReaches($by, $account);
    }

    /**
     * The members of $role with open invitation links, their links held
     * (OpenLinks::hold): for a change of the role, before the accounts.
     *
     * @return list<User>
     */
    public function holdLinksOfRole(Role $role): array
    {
        $issuers = [];
        foreach (User::role($role)->orderBy('id')->get() as $member) {
            $links = $this->links->issuedBy((int) $member->getKey());
            if ($links->exists()) {
                $this->links->hold($links);
                $issuers[] = $member;
            }
        }

        return $issuers;
    }

    /**
     * revokeNoLongerAllowed() for every member of $role, after the role changed:
     * the members are read again under the role lock, so a link issued since
     * holdLinksOfRole() is judged too.
     *
     * @return int how many were revoked
     */
    public function revokeNoLongerAllowedOfRole(Role $role, Actor $by): int
    {
        $revoked = 0;
        foreach (User::role($role)->orderBy('id')->get() as $member) {
            if ($this->links->issuedBy((int) $member->getKey())->exists()) {
                $revoked += $this->revokeNoLongerAllowed($member, $by);
            }
        }

        return $revoked;
    }

    /** Open invitation links the members of $role issued, for the question before a change of it. */
    public function countLinksOfRole(Role $role): int
    {
        return (int) User::role($role)->get()->sum(fn (User $member) => $this->links->issuedBy((int) $member->getKey())->count());
    }

    /**
     * After a role change that takes permissions from $issuer: the open links
     * the account could not issue any more are revoked for good, so a later
     * promotion does not revive them (ADR-0030). Inside the transaction of the
     * change, after it; hold the links (OpenLinks::issuedBy) before the
     * accounts.
     *
     * @return int how many were revoked
     */
    public function revokeNoLongerAllowed(User $issuer, Actor $by): int
    {
        $fresh = User::query()->find((int) $issuer->getKey());
        if ($fresh === null) {
            return 0;
        }
        $held = $this->guard->grantableBy(Actor::user($fresh));
        $revoked = 0;
        foreach ($this->links->issuedBy((int) $fresh->getKey())->orderBy('id')->lockForUpdate()->get() as $invitation) {
            if (! $this->covers($held, $invitation)) {
                $this->links->revokeOne($invitation, $by, 'issuer_lost_permission');
                $revoked++;
            }
        }

        return $revoked;
    }

    /**
     * How many open links of $issuer a role with $permissions would end, for
     * the question before the change.
     *
     * @param  list<Permission>  $permissions
     */
    public function countNoLongerAllowed(User $issuer, array $permissions): int
    {
        return $this->links->issuedBy((int) $issuer->getKey())->get()
            ->filter(fn (Invitation $invitation) => ! $this->covers($permissions, $invitation))->count();
    }

    /**
     * Could an account holding $held issue this link now?
     *
     * @param  list<Permission>  $held
     */
    private function covers(array $held, Invitation $invitation): bool
    {
        $target = $invitation->kind === InvitationKind::Recovery ? $invitation->forUser : null;
        $needed = [Permission::InvitationsCreate, ...($target === null
            ? Roles::permissionsOf(Roles::USER)
            : [Permission::UsersManage, ...$target->grantedPermissions()])];

        return array_filter($needed, fn (Permission $p) => ! in_array($p, $held, true)) === [];
    }

    /**
     * @param  list<Permission>  $permissions
     *
     * @throws PrivilegeEscalation
     */
    private function assertIssuerStands(Actor $by, array $permissions): void
    {
        if ($by->user === null) {
            return;
        }
        // Read now, not from the account the request holds: locked, or signed in before a new password or recovery.
        $now = $this->db->table('users')->where('id', $by->user->getKey())->first(['locked_at', 'sign_in_epoch']);
        $ended = $by->type === Actor::USER && (int) ($now->sign_in_epoch ?? 0) !== (int) ($by->user->getAttributes()['sign_in_epoch'] ?? 0);
        if ($now === null || $now->locked_at !== null || $ended) {
            throw new PrivilegeEscalation($permissions);
        }
    }

    /** @param list<Permission> $permissions */
    private function assertMay(Actor $by, array $permissions): void
    {
        $held = $this->guard->grantableBy($by);
        $missing = array_values(array_filter($permissions, fn (Permission $p) => ! in_array($p, $held, true)));
        if ($missing !== []) {
            throw new PrivilegeEscalation($missing);
        }
    }

    public static function url(#[\SensitiveParameter] string $plainToken): string
    {
        return url('/invite').'#'.$plainToken;
    }

    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** 43 characters of base64url: anything else is no token of ours, and is not looked up. */
    public static function looksLikeAToken(string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{43}\z/', $value) === 1;
    }

    private static function note(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }
        $note = trim($note);
        if (! mb_check_encoding($note, 'UTF-8') || mb_strlen($note) > self::NOTE_MAX || preg_match('/\p{C}/u', $note) === 1) {
            throw new InvalidInvitationRequest(InvalidInvitationRequest::NOTE);
        }

        return $note === '' ? null : $note;
    }

    private static function displayName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        // Cut first: a cut through an emoji sequence leaves a joiner that nothing needs.
        $name = trim(NameForm::withoutHidden(mb_substr(trim($name), 0, 100)));

        return $name === '' ? null : $name;
    }
}
