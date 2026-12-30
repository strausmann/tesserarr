<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use App\Mail\MailQueuePurge;
use Illuminate\Database\Connection;

/**
 * Ends, in a restored database, everything that lets somebody in without
 * proving anything new (ADR-0034): every session and "remember me", every open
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

    /** Runs inside the caller's transaction. */
    public function apply(Connection $db): EndedAccess
    {
        $schema = $db->getSchemaBuilder();

        $sessions = 0;
        $sessionTable = (string) config('session.table', 'sessions');
        if ($schema->hasTable($sessionTable)) {
            $sessions = $db->table($sessionTable)->delete();
        }

        if ($schema->hasTable('users')) {
            if ($schema->hasColumn('users', 'sign_in_epoch')) {
                // The same means as a sign-out everywhere (SignInEpoch): every
                // session carries the number it signed in with. The number is
                // set to the present time, far above any a session can carry,
                // also one made after the backup, and whatever the session driver.
                $now = (int) now()->getTimestamp();
                $db->table('users')->where('sign_in_epoch', '>=', $now)->increment('sign_in_epoch');
                $db->table('users')->where('sign_in_epoch', '<', $now)->update(['sign_in_epoch' => $now]);
            }
            if ($schema->hasColumn('users', 'remember_token')) {
                $db->table('users')->update(['remember_token' => null]);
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

        return new EndedAccess($sessions, $invitations, $links, $requests, $this->mails->discardAll($db));
    }
}
