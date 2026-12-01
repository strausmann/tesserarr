<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use App\Mail\InvalidRecipientKey;
use App\Mail\RecipientKey;
use App\Settings\SettingKey;
use Carbon\CarbonInterval;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The fields of a new invitation from the interface and the token API:
 * `days` (1 to the maximum of the general settings, the instance default
 * when missing) and `note` (a label, at most 100 characters); recipient()
 * reads where the link is mailed to.
 */
final class InvitationRequest
{
    /** @return array{0: CarbonInterval|null, 1: string|null} */
    public static function read(Request $request): array
    {
        $valid = $request->validate([
            'days' => ['nullable', 'integer', 'between:1,'.SettingKey::INVITATION_DAYS_MAX],
            'note' => ['nullable', 'string', 'max:'.InvitationService::NOTE_MAX, 'not_regex:/\p{C}/u'],
        ]);

        $days = $valid['days'] ?? null;
        $note = $valid['note'] ?? null;

        return [$days === null ? null : CarbonInterval::days((int) $days), is_string($note) ? $note : null];
    }

    /**
     * Where the link goes by mail (task 10a): `email` and optionally the
     * recipient's PGP public key `pgp_public_key`. Both stay out of the
     * invitation row; they travel only in the encrypted queued mail.
     *
     * @return array{0: string|null, 1: RecipientKey|null}
     *
     * @throws ValidationException
     */
    public static function recipient(Request $request): array
    {
        $valid = $request->validate([
            'email' => ['nullable', 'string', 'email:rfc', 'max:254'],
            'pgp_public_key' => ['nullable', 'string', 'max:'.RecipientKey::MAX_BYTES],
        ]);
        $email = $valid['email'] ?? null;
        $armored = $valid['pgp_public_key'] ?? null;
        if (is_string($armored) && trim($armored) !== '' && ! is_string($email)) {
            throw ValidationException::withMessages(['email' => __('invitations.invalid.email_for_key')]);
        }

        try {
            $key = is_string($armored) && trim($armored) !== '' ? RecipientKey::fromArmored($armored) : null;
        } catch (InvalidRecipientKey $invalid) {
            throw ValidationException::withMessages(['pgp_public_key' => __('pgp.invalid.'.$invalid->reason)]);
        }

        return [is_string($email) && $email !== '' ? $email : null, $key];
    }
}
