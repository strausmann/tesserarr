<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Invite;

use App\Invitations\Reservation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;

/**
 * The reservation a request may act on (task 11): the one this session holds
 * for the invitation, and only while the invitation row still carries its
 * hash and it has not run out. Another session's reservation, an expired or
 * a replaced one: 403, without saying which.
 */
final class ReservationGate
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function current(Request $request, int $invitationId): Reservation
    {
        $reservation = Reservation::inSession($request->session(), $invitationId);
        abort_if($reservation === null, 403, __('invitations.redeem.reservation_gone'));
        $held = $this->db->table('invitations')
            ->where('id', $invitationId)
            ->where('reservation_hash', $reservation->hash())
            // The database's clock, as InvitationStore::consume() reads it.
            ->whereRaw('reserved_until > now()')
            ->whereNull('redeemed_at')->whereNull('revoked_at')
            ->exists();

        abort_unless($held, 403, __('invitations.redeem.reservation_gone'));

        return $reservation;
    }
}
