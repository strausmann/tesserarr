<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Session\SingleUse;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * The package's VerifyPasskey, accepting one assertion per challenge (ADR-0043): the challenge is used up once it
 * verified, before anything happens on it. Sign-in, second factor and confirmation all verify here.
 */
class SingleUseVerifyPasskey extends VerifyPasskey
{
    protected function validate(AuthenticatorAssertionResponse $response, Passkey $passkey, PublicKeyCredentialRequestOptions $options): CredentialRecord
    {
        $source = parent::validate($response, $passkey, $options);

        if (! SingleUse::claim('passkey_challenge', $options->challenge, SingleUse::forSessionLifetime())) {
            throw InvalidPasskeyException::make(__('Unable to verify passkey. Please try again.'));
        }

        return $source;
    }
}
