<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use App\Mail\MailQueuePurge;
use App\Privacy\EmailConfirmation;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;

/**
 * Ends, in a restored database, everything that lets somebody in without
 * proving anything new (ADR-0034): every session and "remember me", every
 * authenticator app not confirmed yet (ADR-0030), every open
 * invitation, recovery and setup link, every confirmation and link request, and
 * the mails still waiting that carry such links. It needs no other database, so
 * it always runs, also after a `pg_restore` by hand.
 *
 * A backup may be older than the schema this code knows (going back before an
 * upgrade), so each step only touches what the database has.
 */
final class EndAccess
{
    public function __construct(private readonly MailQueuePurge $mails) {}

    /**
     * Runs inside the caller's transaction.
     *
     * @param  int  $carried  the highest sign-in epoch in the database that was in use
     */
    public function apply(Connection $db, int $carried = 0): EndedAccess
    {
        $schema = $db->getSchemaBuilder();

        $sessions = 0;
        $sessionTable = (string) config('session.table', 'sessions');
        if ($schema->hasTable($sessionTable)) {
            $sessions = $db->table($sessionTable)->delete();
        }

        if ($schema->hasTable('users')) {
            // The same means as a sign-out everywhere (SignInEpoch): every
            // session carries the number it signed in with, whatever the session
            // driver. A backup of before the column gets it here (its migration
            // then leaves it alone); without it an old session would count. A
            // narrower column is widened first, so that any number fits.
            $exists = $schema->hasColumn('users', 'sign_in_epoch');
            $schema->table('users', static function (Blueprint $table) use ($exists): void {
                $column = $table->unsignedBigInteger('sign_in_epoch')->default(0);
                if ($exists) {
                    $column->change();
                }
            });
            // Above the present time and above every number in either database:
            // an equal one would let an old session in again.
            $epoch = max((int) now()->getTimestamp(), $carried + 1, (int) $db->table('users')->max('sign_in_epoch') + 1);
            $db->table('users')->update(['sign_in_epoch' => $epoch]);
            if ($schema->hasColumn('users', 'remember_token')) {
                $db->table('users')->update(['remember_token' => null]);
            }
            // An authenticator app begun and not confirmed: whoever read its secret must not see it become a factor.
            if ($schema->hasColumn('users', 'two_factor_pending_secret')) {
                $db->table('users')->update(['two_factor_pending_secret' => null]);
            }
            if ($schema->hasColumn('users', 'two_factor_confirmed_at')) {
                $db->table('users')->whereNull('two_factor_confirmed_at')->update(['two_factor_secret' => null]);
            }
        }

        $invitations = 0;
        if ($schema->hasTable('invitations')) {
            $invitations = $db->table('invitations')
                ->whereNull('redeemed_at')->whereNull('revoked_at')->where('expires_at', '>', now())
                ->update(['revoked_at' => now(), 'updated_at' => now(), 'reserved_until' => null, 'reservation_hash' => null]);
        }

        $links = 0;
        if ($schema->hasTable('email_confirmations')) {
            $links = $db->table('email_confirmations')->whereNull('used_at')->where('expires_at', '>', now())->update(['used_at' => now()]);
        }

        $requests = 0;
        foreach (['link_intents', 'password_reset_tokens'] as $table) {
            if ($schema->hasTable($table)) {
                $requests += $db->table($table)->delete();
            }
        }

        // An address change still waiting goes with its link and reservation.
        $requests += EmailConfirmation::dropAllPendingIn($db);

        return new EndedAccess($sessions, $invitations, $links, $requests, $this->mails->discardAll($db));
    }
}
