<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Header;

use App\Identity\DisabledSignIns;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\NameForm;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use SensitiveParameter;

/**
 * Turns the identity a forward-auth proxy vouches for into an account (task 15).
 * The proxy authenticates; admission stays with the invitation (ADR-0004):
 *
 * 1. Redeeming an invitation (the session carries it): InvitationService::redeem,
 *    in one transaction. A locked account is refused inside it, so the
 *    redemption is not recorded.
 * 2. The identity (`header`, the subject) exists: its account, unless it is locked.
 * 3. Otherwise no account. There is no auto-link: an address in a header is
 *    not a verified address of ours.
 *
 * After either way in, the portal's display name and address are taken over:
 * the name for the account (the portal wins, every time), the address for the
 * identity only. The account address (`users.email`) is never written (task
 * 8a); roles are never read (Spec 9.4).
 *
 * Header identities are never bound by auto-link, so none waits for the own
 * second factor; the trust setting of the method decides at the door (MfaPolicy).
 */
final class HeaderSignIn
{
    public function __construct(
        private readonly IdentityLinker $linker,
        private readonly InvitationService $invitations,
        private readonly ConnectionInterface $db,
        private readonly LoginMethodGuard $guard,
        private readonly DisabledSignIns $disabled,
    ) {}

    /** @throws HeaderSignInFailed */
    public function complete(IdentityClaim $claim, #[SensitiveParameter] ?string $invitation, string $ip, bool $factorAcknowledged = false): User
    {
        if ($invitation !== null) {
            try {
                $user = $this->db->transaction(function () use ($invitation, $claim, $ip, $factorAcknowledged): User {
                    $redeemed = $this->invitations->redeem($invitation, $claim, $ip, $factorAcknowledged);
                    // The shared lock of the guard, then the switch (LoginMethodGuard::enterMethod, #222). Only now that
                    // the account rows are locked, and a refusal rolls the redemption back.
                    if (! $this->guard->enterMethod(LoginMethod::Header)) {
                        throw new HeaderSignInFailed(HeaderSignInFailed::NOT_CONFIGURED);
                    }

                    return $this->unlocked($redeemed->user);
                });
            } catch (InvitationNotRedeemable $e) {
                throw new HeaderSignInFailed(HeaderSignInFailed::INVITATION, $e);
            }
        } else {
            $identity = $this->linker->find($claim);
            if ($identity === null) {
                throw new HeaderSignInFailed(HeaderSignInFailed::NO_ACCOUNT);
            }
            if ($this->disabled->identity($identity)) {
                throw new HeaderSignInFailed(HeaderSignInFailed::DISABLED);
            }
            $user = $this->unlocked($identity->user);
        }

        $this->takeOver($user, $claim);

        return $user;
    }

    /** The portal's name and address, each only when it came and is usable; a bad value changes nothing. */
    private function takeOver(User $user, IdentityClaim $claim): void
    {
        $name = $claim->displayName;
        if ($name !== null && $name !== (string) $user->display_name) {
            $user->forceFill(['display_name' => $name])->save();
        }

        $email = $claim->email;
        if ($email !== null) {
            $identity = $this->linker->find($claim);
            if ($identity instanceof Identity && (int) $identity->user_id === (int) $user->getKey() && $identity->email !== $email) {
                $identity->forceFill(['email' => $email])->save();
            }
        }
    }

    private function unlocked(User $user): User
    {
        if ($user->locked_at !== null) {
            throw new HeaderSignInFailed(HeaderSignInFailed::LOCKED);
        }

        return $user;
    }

    /** The longest name taken over: what InvitationService gives a new account. */
    public const NAME_MAX = 100;

    /** A display name from a header: UTF-8 text without control or formatting characters, nothing invisible, cut to NAME_MAX. */
    public static function usableName(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || ! mb_check_encoding($value, 'UTF-8') || preg_match('/\p{C}/u', str_replace(["\u{200C}", "\u{200D}"], '', $value)) === 1) {
            return null;
        }
        // Cut first: a cut through an emoji sequence leaves a joiner that nothing needs.
        // Never more than a name can come from is looked at, whatever the proxy sends.
        $value = mb_substr($value, 0, 4 * self::NAME_MAX);
        $value = trim(NameForm::withoutHidden(mb_substr(trim(NameForm::withoutHidden($value)), 0, self::NAME_MAX)));

        return $value === '' ? null : $value;
    }

    /** An address from a header: one plausible address, at most 320 characters. */
    public static function usableEmail(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 320 || str_contains($value, ',') || ! mb_check_encoding($value, 'UTF-8') || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $value;
    }
}
