<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Models\User;

/**
 * The way somebody has just shown to sign in with, and what the account looked like when it was checked: its sign-in
 * number, and for a password the hash that was verified. SignInGate holds both against the locked row.
 */
final class SignInWay
{
    private function __construct(
        public readonly string $way,
        public readonly ?int $id,
        public readonly int $epoch,
        public readonly ?string $hash,
    ) {}

    /**
     * @param  User  $checked  the account as it was read for the check of the password
     * @param  int|null  $epoch  the number the password was checked under, where that was an earlier request
     */
    public static function password(User $checked, ?int $epoch = null): self
    {
        $hash = $checked->getAttributes()['password'] ?? null;

        return new self(DisabledSignIns::PASSWORD, null, $epoch ?? self::epochOf($checked), is_string($hash) ? $hash : '');
    }

    public static function passkey(User $checked, int $id): self
    {
        return new self(DisabledSignIns::PASSKEY, $id, self::epochOf($checked), null);
    }

    public static function identity(User $checked, int $id): self
    {
        return new self(DisabledSignIns::IDENTITY, $id, self::epochOf($checked), null);
    }

    private static function epochOf(User $checked): int
    {
        return (int) ($checked->getAttributes()['sign_in_epoch'] ?? 0);
    }
}
