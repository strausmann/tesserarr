<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * The package's GenerateRegistrationOptions, refusing an account that may hold no more passkeys before the device is
 * asked to make one: a passkey refused on saving stays on the device and opens nothing. The check that counts is the
 * one under the account lock (StorePasskeyForLiveSession). Only where an account adds a passkey to itself: the
 * redemption of an invitation, a recovery among them, has its own route (ADR-0047, point 3).
 */
class GenerateRegistrationOptionsWithinLimit extends GenerateRegistrationOptions
{
    public function __invoke(Authenticatable $user): PublicKeyCredentialCreationOptions
    {
        if (request()->routeIs('passkey.registration-options') && $user instanceof User && StorePasskeyForLiveSession::isFull($user)) {
            throw InvalidPasskeyException::make(__('passkeys.limit', ['max' => StorePasskeyForLiveSession::MAX_PASSKEYS]));
        }

        return parent::__invoke($user);
    }
}
