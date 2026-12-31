<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use App\Identity\LoginMethod;
use App\Models\User;
use Laravel\Passkeys\Actions\StorePasskey;
use SensitiveParameter;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * The first way to sign in that a redemption brings (Spec 9.2, task 11): a
 * password, or a passkey (an account without a password). It is bound to
 * the account inside the transaction of InvitationService::complete(), after
 * the account exists, so a failure leaves no account and the invitation
 * unused.
 */
final readonly class FirstFactor
{
    private function __construct(
        public LoginMethod $method,
        #[SensitiveParameter] private ?string $password,
        private ?PublicKeyCredential $credential,
        private ?PublicKeyCredentialCreationOptions $options,
        private ?string $name,
    ) {}

    public static function password(#[SensitiveParameter] string $password): self
    {
        return new self(LoginMethod::Password, $password, null, null, null);
    }

    public static function passkey(PublicKeyCredential $credential, PublicKeyCredentialCreationOptions $options, string $name): self
    {
        return new self(LoginMethod::Passkey, null, $credential, $options, $name);
    }

    /** Stores the factor for $user, which is saved already. */
    public function bindTo(User $user): void
    {
        if ($this->method === LoginMethod::Password) {
            $user->forceFill(['password' => (string) $this->password, 'password_changed_at' => now()])->save();

            return;
        }

        // StorePasskey checks the attestation against the options of this
        // redemption (challenge, origin, RP ID, user verification) and
        // throws when they do not match.
        app(StorePasskey::class)($user, (string) $this->name, $this->credential ?? throw new \LogicException('passkey without credential'), $this->options ?? throw new \LogicException('passkey without options'));
    }
}
