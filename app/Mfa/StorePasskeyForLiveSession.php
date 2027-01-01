<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Models\User;
use App\Session\SingleUse;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * The package's StorePasskey, with the account row locked and the session checked when the passkey is written
 * (LiveSession, S1/I3): a request that a reset overtook cannot leave the new passkey behind, and that passkey would
 * carry the second factor with it. The package action is bound to this class (FortifyServiceProvider). The redemption of
 * an invitation uses it too: there the account is not signed in, so LiveSession lets it pass.
 *
 * A challenge registers one passkey (ADR-0043). An account holds at most MAX_PASSKEYS that work: checked where an
 * account adds one to itself, and where it switches one on again (SwitchedOffSignInController). A recovery is not held
 * to it, because it switches the old ones off afterwards (ADR-0037).
 */
class StorePasskeyForLiveSession extends StorePasskey
{
    public const MAX_PASSKEYS = 20;

    /** Switched-off passkeys do not count: they would keep the account from getting a new one. */
    public static function isFull(User $user): bool
    {
        return $user->passkeys()->whereNull('disabled_at')->count() >= self::MAX_PASSKEYS;
    }

    protected function validate(AuthenticatorAttestationResponse $response, PublicKeyCredentialCreationOptions $options): CredentialRecord
    {
        $source = parent::validate($response, $options);

        if (! SingleUse::claim('passkey_challenge', $options->challenge, SingleUse::forSessionLifetime())) {
            throw InvalidPasskeyException::make(__('Unable to register passkey. Please try again.'));
        }

        return $source;
    }

    public function createPasskey(PasskeyUser $user, string $name, CredentialRecord $source): Passkey
    {
        return DB::transaction(function () use ($user, $name, $source): Passkey {
            LiveSession::lockAccount($user instanceof User && $user->exists ? $user : null);

            if (request()->routeIs('passkey.store') && $user instanceof User && self::isFull($user)) {
                throw InvalidPasskeyException::make(__('passkeys.limit', ['max' => self::MAX_PASSKEYS]));
            }

            return parent::createPasskey($user, $name, $source);
        });
    }
}
