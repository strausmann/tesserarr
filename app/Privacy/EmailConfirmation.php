<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Privacy;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Concurrency\ConcurrencyBarrier;
use App\Identity\WaitingRecovery;
use App\Invitations\OpenLinks;
use App\Mail\ConfirmEmailMail;
use App\Mail\EmailChangeRequestedMail;
use App\Mail\InvalidRecipientKey;
use App\Mail\MailQueuePurge;
use App\Mail\OutgoingMail;
use App\Mail\RecipientKey;
use App\Mail\WithoutKeyPolicy;
use App\Mfa\ConfirmationProof;
use App\Mfa\LiveSession;
use App\Mfa\SecurityAction;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;

/**
 * The account address and its confirmation (task 8a, Spec 16.16). The one
 * writer of users.email, email_bidx, email_confirmed_at, pending_email*
 * and account_email_claims (PHPStan rule OnlyEmailConfirmationWritesAccountEmail;
 * App\Privacy\PiiRotation rewrites them under a new key only).
 *
 * The address is a sign-in name (task 11) and the target of mail, so it only
 * counts once its owner opened the link sent to it:
 *
 * - request() writes the new address to pending_email and reserves it for
 *   RESERVATION_HOURS in account_email_claims, whose primary key on the blind
 *   index makes an address unique across confirmed and reserved addresses.
 *   A confirmed old address stays valid until then and is told about the
 *   change. The link holds a token of TOKEN_BYTES random bytes; only its
 *   SHA-256 is stored, valid for LINK_MINUTES. Asking again within the
 *   reservation sends a new link and keeps the reservation's end.
 * - confirm() uses the token once (UPDATE … WHERE used_at IS NULL AND
 *   expires_at > now()) and moves the reserved address to email.
 * - release() (an operator) and releaseExpired() (the scheduler, hourly)
 *   free a reservation; request() frees an expired one of the same address
 *   in its own transaction first, so an address is blocked for 24 hours at
 *   most by somebody who cannot read its mailbox.
 *
 * "This address belongs to another account" is a deliberate answer (Spec
 * 16.16): it never names the account, every refusal is logged
 * (email.claim_rejected), and a user can check at most CHECKS_PER_HOUR
 * addresses an hour.
 *
 * Changing the own confirmed address needs a fresh second factor
 * (ConfirmationProof, task 11, pre-flight K14) and is possible on the own
 * page only (refuseOwnChange()); an operator may change somebody else's.
 */
final class EmailConfirmation
{
    public const RESERVATION_HOURS = 24;

    public const LINK_MINUTES = 60;

    public const CHECKS_PER_HOUR = 10;

    public const TOKEN_BYTES = 32;

    /**
     * Every transaction locks account rows first, then claims, then links.
     * Two requests can still lock two account rows in opposite order (each
     * its own, then the owner of an expired reservation of the address it
     * wants); PostgreSQL then aborts one, and it is run again (Laravel retries
     * a transaction on a deadlock up to this many times).
     */
    public const ATTEMPTS = 3;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ConcurrencyBarrier $barrier,
        private readonly AuditLogger $audit,
        private readonly AccountEmailPolicy $policy,
        private readonly RateLimiter $limiter,
        private readonly OutgoingMail $mail,
        private readonly OpenLinks $links,
        private readonly MailQueuePurge $queue,
        private readonly WaitingRecovery $waiting,
    ) {}

    /**
     * Reserves $email for $user and sends the link. $authorise runs first in
     * the transaction of the change (an operator's permission check under
     * its locks, RoleGuard); what it throws leaves the method unchanged.
     *
     * @param  (callable(): void)|null  $authorise
     *
     * @throws EmailEntryDisabled when the operator switch is off or no transport exists
     * @throws EmailClaimThrottled after CHECKS_PER_HOUR checks of the actor within the hour
     * @throws EmailAlreadyClaimed when another account holds the address
     * @throws EmailKeyUnusable when the account's stored PGP key no longer encrypts
     */
    public function request(User $user, string $email, Actor $by, ?callable $authorise = null, ?ConfirmationProof $proof = null): void
    {
        $refusal = $this->policy->refusal();
        if ($refusal !== null) {
            throw new EmailEntryDisabled($refusal);
        }

        $email = trim($email);
        $bidx = BlindIndex::of($email);
        $now = Date::now();

        $before = $this->db->table('users')->where('id', $user->id)
            ->first(['email_confirmed_at', 'pending_email_bidx', 'pending_email_reserved_until']);
        if ($before !== null) {
            self::refuseOwnChange($user, $by, $before->email_confirmed_at !== null && self::activeReservation($before, $email, $now) === null, $proof);
        }

        $this->throttle($by);

        // Checked and tried again while the key is replaced between its check and the lock.
        $attempt = 1;
        do {
            $sent = $this->reserve($user, $email, $bidx, $now, $by, $authorise, $proof);
        } while ($sent === false && $attempt++ < self::ATTEMPTS);

        if ($sent === false) {
            throw new EmailKeyUnusable('changed', $by->type === Actor::USER && $by->id === $user->id);
        }
        if ($sent === null) {
            return;
        }
        if (isset($sent['key_missing'])) {
            $this->audit->record(AuditAction::EmailRequested, $by, $user, ['reason' => 'key_missing'], AuditOutcome::Denied);

            throw new EmailKeyRequired($by->type === Actor::USER && $by->id === $user->id);
        }
        $this->audit->record(AuditAction::EmailRequested, $by, $user, ['reason' => 'key_invalid', 'key' => $sent['key_invalid']], AuditOutcome::Denied);

        throw new EmailKeyUnusable($sent['key_invalid'], $by->type === Actor::USER && $by->id === $user->id);
    }

    /**
     * The transaction of request(): null when it is done (the mails are queued, or there is nothing to send), false
     * when the key was replaced since its check, else why nothing was done.
     *
     * The stored key is checked BEFORE it: a check takes seconds and one of the slots of KeyCheck, which on the
     * database cache would stay taken for everybody until the commit. Inside, under the account's row lock, only
     * that the key is still the one checked is established, and what the check found is told only after the
     * authorisation: what a caller learns about the key needs the right to change the account.
     *
     * @param  (callable(): void)|null  $authorise
     * @return array{key_invalid: string}|array{key_missing: true}|false|null
     *
     * @throws EmailAlreadyClaimed
     * @throws EmailEntryDisabled
     */
    private function reserve(User $user, string $email, string $bidx, CarbonInterface $now, Actor $by, ?callable $authorise, ?ConfirmationProof $proof): array|false|null
    {
        [$checkedKey, $unusable] = $this->checkStoredKey($user->id);

        try {
            return $this->db->transaction(function () use ($user, $email, $bidx, $now, $by, $authorise, $proof, $checkedKey, $unusable): array|false|null {
                if ($authorise !== null) {
                    $authorise();
                }

                LiveSession::lockAccount($by->user);
                $row = $this->db->table('users')->where('id', $user->id)->lockForUpdate()
                    ->first(['email_bidx', 'email_confirmed_at', 'pending_email_bidx', 'pending_email_reserved_until', 'pgp_public_key']);
                if ($row === null) {
                    return null;
                }
                // The address stays while a recovery of the account waits (ADR-0037); the resend of a link too.
                if ($this->waiting->bars($user, $by)) {
                    throw new EmailEntryDisabled('recovery_waiting');
                }

                if ($row->pgp_public_key !== $checkedKey) {
                    return false;
                }
                if ($unusable !== null) {
                    return ['key_invalid' => $unusable];
                }
                if ($row->pgp_public_key === null && ! $this->mail->allowsPlainText()) {
                    return ['key_missing' => true];
                }

                // Already the confirmed address of this account, also while
                // it still carries the index of the previous blind index key.
                if ($row->email_confirmed_at !== null && in_array($row->email_bidx, BlindIndex::candidates($email), true)) {
                    return null;
                }

                // The link of the address already waiting on the account may
                // be sent again, also when a confirmed one exists (an operator
                // entered it): that changes nothing the owner has not to
                // confirm anyway.
                // While the blind index key changes, that reservation may
                // still carry the index under the previous key: the new link
                // carries the same index, so it confirms that reservation.
                $reserved = self::activeReservation($row, $email, $now);
                $ownReservation = $reserved !== null;
                $linkBidx = $reserved ?? $bidx;

                // Under the lock as well: the address may have been confirmed meanwhile.
                self::refuseOwnChange($user, $by, $row->email_confirmed_at !== null && ! $ownReservation, $proof);

                $this->dropExpiredReservation($email, $now);
                $this->refuseIfHeldUnderPreviousKey($email, $bidx, $user->id, $now);

                if (! $ownReservation) {
                    $this->dropReservationOf($user->id);
                }

                $this->barrier->reached('email.claim');

                if (! $ownReservation) {
                    $until = $this->reservationEnd($user->id, $email, $bidx, $now);
                    $this->db->table('account_email_claims')->insert([
                        'bidx' => $bidx, 'user_id' => $user->id, 'kind' => 'pending', 'reserved_until' => $until,
                    ]);
                    $this->db->table('users')->where('id', $user->id)->update([
                        'pending_email' => app(PiiEncrypter::class)->encrypt($email),
                        'pending_email_bidx' => $bidx,
                        'pending_email_reserved_until' => $until,
                    ]);
                }

                // A new link replaces every older one of the account.
                $this->db->table('email_confirmations')->where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => $now]);
                $token = rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
                $confirmation = (int) $this->db->table('email_confirmations')->insertGetId([
                    'user_id' => $user->id,
                    'email_bidx' => $linkBidx,
                    'token_hash' => hash('sha256', $token),
                    'expires_at' => $now->addMinutes(self::LINK_MINUTES),
                    'created_at' => $now,
                ]);

                $this->audit->record(AuditAction::EmailRequested, $by, $user, ['resent' => $ownReservation]);

                $this->queueMails($user->fresh() ?? $user, $email, $token, $confirmation, $row->email_confirmed_at !== null && ! $ownReservation);

                return null;
            }, self::ATTEMPTS);
        } catch (UniqueConstraintViolationException|EmailAlreadyClaimed) {
            $this->audit->record(AuditAction::EmailClaimRejected, $by, $user, [], AuditOutcome::Denied);

            throw new EmailAlreadyClaimed;
        }
    }

    /**
     * Queued with the reservation, in its transaction: neither mail can be lost between the change and the queue, and
     * the notice to the confirmed address never waits for the link to the new one. No key is checked here (the
     * worker seals them).
     */
    private function queueMails(User $fresh, string $email, string $token, int $confirmation, bool $changes): void
    {
        $old = $fresh->confirmedEmail();
        if ($changes && $old !== null) {
            $this->mail->queueWithin($old, $fresh->locale, (new EmailChangeRequestedMail($fresh->username, $fresh->pgp_public_key))->forAccount($fresh->id));
        }
        $this->mail->queueWithin($email, $fresh->locale, (new ConfirmEmailMail(
            self::link($token),
            self::LINK_MINUTES,
            $fresh->username,
            $fresh->pgp_public_key,
        ))->forAccount($fresh->id)->forConfirmation($confirmation));
    }

    /**
     * The confirmation link and the change notice are encrypted to the stored
     * key of the account (task 10a). A key that expired or was revoked since
     * would fail the mail in the worker, after the page said "link sent", so
     * request() refuses it before anything is reserved or queued. Returns the
     * column as stored (encrypted, or null without a key) and the reason of
     * the key (InvalidRecipientKey::REASONS), or null while it encrypts.
     *
     * @return array{?string, ?string}
     */
    private function checkStoredKey(int $userId): array
    {
        $stored = $this->db->table('users')->where('id', $userId)->value('pgp_public_key');
        if (! is_string($stored)) {
            return [null, WithoutKeyPolicy::heldBack($userId) ? 'held' : null];
        }
        try {
            RecipientKey::assertUsable(app(PiiEncrypter::class)->decrypt($stored));
        } catch (InvalidRecipientKey $invalid) {
            return [$stored, $invalid->reason];
        }

        return [$stored, null];
    }

    /**
     * Uses the link once and makes the reserved address the account address.
     *
     * @throws InvalidConfirmationLink
     */
    public function confirm(string $token): User
    {
        $now = Date::now();

        $hash = hash('sha256', $token);

        $userId = $this->db->transaction(function () use ($hash, $now): int {
            // The account row first, then the link: the same order as
            // request() and release(), which hold the account row while they
            // void older links. The other order deadlocks with a resend.
            $owner = $this->db->table('email_confirmations')->where('token_hash', $hash)->value('user_id');
            if ($owner === null) {
                throw new InvalidConfirmationLink;
            }

            // The links before the account (ADR-0025): a new address may end them (below).
            $this->links->hold($this->links->recoveryFor((int) $owner));
            $user = $this->db->table('users')->where('id', $owner)->lockForUpdate()
                ->first(['pending_email_bidx', 'pending_email_reserved_until', 'email_confirmed_at', 'locked_at']);

            $link = $this->db->selectOne(
                'update email_confirmations set used_at = ? where token_hash = ? and used_at is null and expires_at > ? returning user_id, email_bidx',
                [$now, $hash, $now],
            );
            if ($link === null) {
                throw new InvalidConfirmationLink;
            }
            $claim = $this->db->table('account_email_claims')->where('bidx', $link->email_bidx)->lockForUpdate()->first(['user_id', 'kind']);

            // A locked account changes nothing; its link is used up.
            $valid = $user !== null
                && $user->locked_at === null
                && $user->pending_email_bidx === $link->email_bidx
                && $user->pending_email_reserved_until !== null
                && Date::parse((string) $user->pending_email_reserved_until)->isAfter($now)
                && $claim !== null && (int) $claim->user_id === (int) $link->user_id && $claim->kind === 'pending';

            if (! $valid) {
                // Keep the link used: a refused link is not tried a second time.
                return 0;
            }

            $this->db->table('account_email_claims')->where('user_id', $link->user_id)->where('kind', 'confirmed')->delete();
            $this->db->table('account_email_claims')->where('bidx', $link->email_bidx)
                ->update(['kind' => 'confirmed', 'reserved_until' => null]);
            // The ciphertext moves as it is; the address is never decrypted here.
            $this->db->update(
                'update users set email = pending_email, email_bidx = pending_email_bidx, email_confirmed_at = ?, '
                .'pending_email = null, pending_email_bidx = null, pending_email_reserved_until = null where id = ?',
                [$now, $link->user_id],
            );
            $this->db->table('email_reservation_history')->where('user_id', $link->user_id)->where('bidx', $link->email_bidx)->delete();

            // The address was replaced (ADR-0030): recovery links sent to the old one, or waiting to be, end with it.
            if ($user->email_confirmed_at !== null) {
                $account = User::query()->findOrFail((int) $link->user_id);
                $this->links->revoke($this->links->recoveryFor($account->id), Actor::user($account), 'email_changed');
                $this->queue->forgetRecoveryLinks($account->id);
            }

            return (int) $link->user_id;
        }, self::ATTEMPTS);

        if ($userId === 0) {
            throw new InvalidConfirmationLink;
        }

        $user = User::query()->findOrFail($userId);
        $this->audit->record(AuditAction::EmailConfirmed, Actor::user($user), $user);

        return $user;
    }

    /**
     * An operator frees the reservation of $user at once (logged).
     *
     * @param  (callable(): void)|null  $authorise  as in request()
     * @param  bool  $block  whether the account has to wait before it may ask for the released address again (ADR-0030)
     */
    public function release(User $user, Actor $by, ?callable $authorise = null, bool $block = true): void
    {
        $this->db->transaction(function () use ($user, $by, $authorise, $block): void {
            if ($authorise !== null) {
                $authorise();
            }
            $this->db->table('users')->where('id', $user->id)->lockForUpdate()->first(['id']);
            if ($block) {
                $this->db->table('email_reservation_history')
                    ->where('user_id', $user->id)
                    ->whereIn('bidx', $this->db->table('account_email_claims')->where('user_id', $user->id)->where('kind', 'pending')->select('bidx'))
                    ->update(['blocked_until' => Date::now()->addHours(self::RESERVATION_HOURS)]);
            }
            if ($this->dropReservationOf($user->id) > 0) {
                $this->audit->record(AuditAction::EmailReservationReleased, $by, $user);
            }
        }, self::ATTEMPTS);
    }

    /**
     * The scheduler, hourly: frees every reservation that ran out, each one logged as done by $by (the
     * console of the scheduler). Returns their number.
     */
    public function releaseExpired(Actor $by): int
    {
        $now = Date::now();

        $accounts = $this->db->table('account_email_claims')
            ->where('kind', 'pending')->where('reserved_until', '<=', $now)
            ->orderBy('user_id')->pluck('user_id');

        $released = 0;
        foreach ($accounts as $userId) {
            // The account row first, then its claim, as request() does; the
            // claim is checked again under the lock (a new request may have
            // replaced it meanwhile).
            $released += $this->db->transaction(function () use ($userId, $now, $by): int {
                $this->db->table('users')->where('id', $userId)->lockForUpdate()->first(['id']);
                $expired = $this->db->table('account_email_claims')
                    ->where('user_id', $userId)->where('kind', 'pending')->where('reserved_until', '<=', $now)
                    ->lockForUpdate()->first(['bidx']);
                if ($expired === null) {
                    return 0;
                }

                $freed = $this->dropReservationOf((int) $userId);
                $owner = User::query()->find((int) $userId);
                if ($freed > 0 && $owner !== null) {
                    $this->audit->record(AuditAction::EmailReservationReleased, $by, $owner, ['expired' => true]);
                }

                return $freed;
            }, self::ATTEMPTS);
        }

        // Past their two days (reservationEnd) and no longer blocked.
        $this->db->table('email_reservation_history')
            ->where('first_reserved_at', '<=', $now->subHours(2 * self::RESERVATION_HOURS))
            ->where(fn ($q) => $q->whereNull('blocked_until')->orWhere('blocked_until', '<=', $now))
            ->delete();

        // Pending fields without a claim (none are written so, but cleared all the same).
        $this->db->table('users')->whereNotNull('pending_email_reserved_until')->where('pending_email_reserved_until', '<=', $now)
            ->update(['pending_email' => null, 'pending_email_bidx' => null, 'pending_email_reserved_until' => null]);

        return $released;
    }

    /**
     * The account whose confirmed address $email is, for the sign-in by
     * address (task 11). A reserved, unconfirmed address finds nobody.
     */
    public function confirmedOwnerOf(string $email): ?User
    {
        return User::query()->whereIn('email_bidx', BlindIndex::candidates($email))->whereNotNull('email_confirmed_at')->first();
    }

    /**
     * The link of the confirmation mail, built from APP_URL and never from the
     * request: a forged Host header must not send the token to another
     * domain, and a queued mail has no request at all.
     */
    public static function link(string $token): string
    {
        return rtrim((string) config('app.url'), '/').route('email.confirm.show', [], false).'#'.$token;
    }

    /**
     * An account changes its own confirmed address only with a fresh second
     * factor (ConfirmationProof for SecurityAction::ChangeEmail, task 11;
     * pre-flight K14), whatever the path: the own page brings the proof, the
     * operator's user page and a token cannot, so they are refused for the
     * own address. Entering a first address, and an operator changing
     * somebody else's, need no proof.
     *
     * @throws EmailEntryDisabled
     */
    private static function refuseOwnChange(User $user, Actor $by, bool $confirmed, ?ConfirmationProof $proof): void
    {
        $own = in_array($by->type, [Actor::USER, Actor::TOKEN], true) && $by->id === (int) $user->getKey();
        $proven = $proof !== null && $by->type === Actor::USER && $proof->userId === (int) $user->getKey()
            && $proof->action === SecurityAction::ChangeEmail;
        if ($confirmed && $own && ! $proven) {
            throw new EmailEntryDisabled('confirmed_exists');
        }
    }

    /**
     * The index of the reservation on this account row when $email is the
     * address waiting there (under the current or the previous blind index
     * key) and it has not run out; null otherwise.
     */
    private static function activeReservation(object $row, string $email, \DateTimeInterface $now): ?string
    {
        $pending = $row->pending_email_bidx ?? null;

        return is_string($pending) && in_array($pending, BlindIndex::candidates($email), true)
            && ($row->pending_email_reserved_until ?? null) !== null
            && Date::parse((string) $row->pending_email_reserved_until)->isAfter($now)
            ? $pending : null;
    }

    /** @throws EmailClaimThrottled */
    private function throttle(Actor $by): void
    {
        if ($by->type !== Actor::USER) {
            return;
        }

        $key = 'email-claim:'.$by->id;
        if ($this->limiter->tooManyAttempts($key, self::CHECKS_PER_HOUR)) {
            throw new EmailClaimThrottled($this->limiter->availableIn($key));
        }

        $this->limiter->hit($key, 3600);
    }

    /**
     * While the blind index key changes, claims not yet rotated carry the
     * index under the previous key; the primary key cannot see that they are
     * the same address. Such a claim of another account (confirmed, or
     * reserved and not run out) holds the address as well.
     *
     * @throws EmailAlreadyClaimed
     */
    private function refuseIfHeldUnderPreviousKey(string $email, string $bidx, int $userId, \DateTimeInterface $now): void
    {
        $previous = array_values(array_diff(BlindIndex::candidates($email), [$bidx]));
        if ($previous === []) {
            return;
        }

        $held = $this->db->table('account_email_claims')
            ->whereIn('bidx', $previous)
            ->where('user_id', '<>', $userId)
            ->where(fn ($q) => $q->where('kind', 'confirmed')->orWhere('reserved_until', '>', $now))
            ->lockForUpdate()
            ->first(['bidx']) !== null;

        if ($held) {
            throw new EmailAlreadyClaimed;
        }
    }

    /**
     * Until when a new reservation of $email by the account holds: 24 hours
     * from the first one, however often the account switched addresses in
     * between (ADR-0030). Once those are over, or after an operator released
     * it, the account waits a day before it can ask for the address again.
     * Called under the account's row lock.
     *
     * @throws EmailReservationBlocked while the account has to wait
     */
    private function reservationEnd(int $userId, string $email, string $bidx, CarbonInterface $now): CarbonInterface
    {
        $row = $this->db->table('email_reservation_history')
            ->where('user_id', $userId)->whereIn('bidx', BlindIndex::candidates($email))
            ->orderByDesc('first_reserved_at')->first(['first_reserved_at', 'blocked_until']);

        // After a release, its wait alone counts: once over, the address is asked for anew.
        if ($row !== null && $row->blocked_until !== null) {
            $blocked = Date::parse((string) $row->blocked_until);
            if ($blocked->isAfter($now)) {
                throw new EmailReservationBlocked((int) ceil($now->diffInSeconds($blocked) / 3600));
            }
        } elseif ($row !== null) {
            $first = Date::parse((string) $row->first_reserved_at);
            $end = $first->addHours(self::RESERVATION_HOURS);
            if ($end->isAfter($now)) {
                // Kept under the index the claim is written with, which a change of the key has moved since (and
                // release() looks it up by).
                $this->db->table('email_reservation_history')
                    ->where('user_id', $userId)->whereIn('bidx', BlindIndex::candidates($email))->delete();
                $this->db->table('email_reservation_history')->insert(
                    ['user_id' => $userId, 'bidx' => $bidx, 'first_reserved_at' => $row->first_reserved_at, 'blocked_until' => null],
                );

                return $end;
            }
            $free = $end->addHours(self::RESERVATION_HOURS);
            if ($free->isAfter($now)) {
                throw new EmailReservationBlocked((int) ceil($now->diffInSeconds($free) / 3600));
            }
        }

        $this->db->table('email_reservation_history')->upsert(
            [['user_id' => $userId, 'bidx' => $bidx, 'first_reserved_at' => $now, 'blocked_until' => null]],
            ['user_id', 'bidx'],
            ['first_reserved_at', 'blocked_until'],
        );

        return $now->addHours(self::RESERVATION_HOURS);
    }

    /** A reservation of the address that ran out no longer holds it. */
    private function dropExpiredReservation(string $email, \DateTimeInterface $now): void
    {
        // Under every index the address may have, the previous blind index
        // key included, so an expired reservation of the old key cannot
        // survive beside a new one.
        $expired = $this->db->table('account_email_claims')
            ->whereIn('bidx', BlindIndex::candidates($email))->where('kind', 'pending')->where('reserved_until', '<=', $now)
            ->orderBy('user_id')->pluck('user_id');

        foreach ($expired as $userId) {
            // That account's row first, then its claim (checked again): the
            // lock order of request(), confirm(), release() and releaseExpired().
            $this->db->table('users')->where('id', $userId)->lockForUpdate()->first(['id']);
            $still = $this->db->table('account_email_claims')
                ->where('user_id', $userId)->where('kind', 'pending')->where('reserved_until', '<=', $now)
                ->lockForUpdate()->first(['bidx']);
            if ($still !== null) {
                $this->dropReservationOf((int) $userId);
            }
        }
    }

    /**
     * Drops every address change still waiting in $db, the database a restore
     * brought back (ADR-0034), as containing an account drops its own
     * (ADR-0030); confirmed addresses stay. The caller voids the links.
     * Returns the number of claims dropped.
     */
    public static function dropAllPendingIn(Connection $db): int
    {
        if (! $db->getSchemaBuilder()->hasTable('account_email_claims')) {
            return 0;
        }
        $dropped = $db->table('account_email_claims')->where('kind', 'pending')->delete();
        $db->table('users')->whereNotNull('pending_email_reserved_until')
            ->update(['pending_email' => null, 'pending_email_bidx' => null, 'pending_email_reserved_until' => null]);

        return $dropped;
    }

    /**
     * The account addresses of a database a restore brought back (ADR-0034): the accounts of $clear lose their
     * confirmed address, then those of $take get the one the database in use holds for them (ciphertext and time of
     * confirmation, as they are). Clearing all of them first lets two accounts swap. Returns the accounts of $take
     * that could not get theirs: another account holds it in this database.
     *
     * @param  list<int>  $clear
     * @param  array<int, array{string, string}>  $take  account => sealed address, confirmed at
     * @return list<int>
     */
    public static function carryOverIn(Connection $db, array $clear, array $take): array
    {
        if ($clear === []) {
            return [];
        }
        // A backup from before addresses were confirmed: without the column nothing counts, and nothing is kept that
        // its migration would take for a confirmed one.
        if (! $db->getSchemaBuilder()->hasColumn('users', 'email_confirmed_at')) {
            $db->table('users')->whereIn('id', $clear)->update(['email' => null]);

            return array_keys($take);
        }
        $db->table('account_email_claims')->whereIn('user_id', $clear)->where('kind', 'confirmed')->delete();
        $db->table('users')->whereIn('id', $clear)->update(['email' => null, 'email_bidx' => null, 'email_confirmed_at' => null]);

        $refused = [];
        foreach ($take as $id => [$sealed, $confirmedAt]) {
            $address = app(PiiEncrypter::class)->decrypt($sealed);
            $bidx = BlindIndex::of($address);
            // A change still waiting ends with the restore anyway (dropAllPendingIn).
            $db->table('account_email_claims')->whereIn('bidx', BlindIndex::candidates($address))->where('kind', 'pending')->delete();
            if ($db->table('account_email_claims')->whereIn('bidx', BlindIndex::candidates($address))->exists()) {
                $refused[] = $id;

                continue;
            }
            $db->table('account_email_claims')->insert(['bidx' => $bidx, 'user_id' => $id, 'kind' => 'confirmed']);
            $db->table('users')->where('id', $id)->update(['email' => $sealed, 'email_bidx' => $bidx, 'email_confirmed_at' => $confirmedAt]);
        }

        return $refused;
    }

    /**
     * No confirmed address of a database that was not compared counts (ADR-0034). Returns how many lost theirs.
     */
    public static function unconfirmAllIn(Connection $db): int
    {
        $schema = $db->getSchemaBuilder();
        if (! $schema->hasColumn('users', 'email')) {
            return 0;
        }
        $held = $db->table('users')->whereNotNull('email');
        if ($schema->hasColumn('users', 'email_confirmed_at')) {
            $held->whereNotNull('email_confirmed_at');
        }
        $ids = array_map(intval(...), $held->pluck('id')->all());
        self::carryOverIn($db, array_values($ids), []);

        return count($ids);
    }

    /** Frees the reservation of an account and voids its open links. Returns the number of claims freed. */
    private function dropReservationOf(int $userId): int
    {
        $freed = $this->db->table('account_email_claims')->where('user_id', $userId)->where('kind', 'pending')->delete();
        $this->db->table('users')->where('id', $userId)
            ->update(['pending_email' => null, 'pending_email_bidx' => null, 'pending_email_reserved_until' => null]);
        $this->db->table('email_confirmations')->where('user_id', $userId)->whereNull('used_at')->update(['used_at' => Date::now()]);

        return $freed;
    }
}
