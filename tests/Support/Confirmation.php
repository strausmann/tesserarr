<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\ConfirmationProof;
use App\Mfa\ProofKind;
use App\Mfa\SecurityAction;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Session values that hold a fresh ConfirmationProof of $user for each of
 * $actions, as ConfirmationController leaves them: for `withSession()` of a
 * test that is not about the confirmation itself.
 *
 * @return array<string, array<string, array<string, mixed>>>
 */
function confirmedFor(User $user, SecurityAction ...$actions): array
{
    $proofs = [];
    foreach ($actions as $action) {
        $proofs[$action->value] = (new ConfirmationProof(ProofKind::Passkey, (int) $user->getKey(), $action, CarbonImmutable::now(), bin2hex(random_bytes(16))))
            ->toSession((string) config('app.key'));
    }

    return ['confirmation.proofs' => $proofs];
}
