<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Accounts\SignInReview;
use App\Audit\Actor;
use App\Console\Commands\Concerns\FindsAccounts;
use App\Console\Commands\Concerns\MailsInvitations;
use App\Console\Commands\Concerns\ReadsInvitationDays;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Invitations\InvalidInvitationRequest;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Invitations\IssuedInvitation;
use App\Mail\InvitationMailer;
use App\Settings\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Issues a recovery invitation (Spec 9.3, last resort): the link binds a new
 * sign-in method to the existing account, which keeps its role, grants and
 * history. The account is named by its username. It is short-lived (one day,
 * three at most): it opens an existing account.
 */
final class InviteRecovery extends Command
{
    use FindsAccounts, MailsInvitations, ReadsInvitationDays;

    protected $signature = 'tesserarr:invite:recovery
        {username? : the account that gets a new way in}
        {--id= : the account by its number, instead of the username}
        {--enable-password : switch the sign-in with a password on with the invitation, when a link could not be used without it}
        {--enable-passkey : switch the sign-in with a passkey on with the invitation, for an account whose second factor is lost}
        {--days= : how many days the link stays valid, 1 to 3 (default: one day)}
        {--mail : also send the link to the confirmed address of the account, encrypted to its PGP key when it has one}';

    protected $description = 'Issue a recovery invitation: a link that adds a sign-in method to an existing account';

    public function handle(InvitationService $invitations, InvitationMailer $mailer, Settings $settings, SignInReview $review): int
    {
        $user = $this->findNamedAccount($this->argument('username'), $this->option('id'));
        [$valid, $ttl] = $this->invitationDays();
        if ($user === null || ! $valid) {
            return self::FAILURE;
        }
        $enable = array_values(array_filter(
            [LoginMethod::Password, LoginMethod::Passkey],
            fn (LoginMethod $method): bool => $this->option('enable-'.$method->value) === true,
        ));

        try {
            // One transaction: no invitation, no change to the sign-in methods.
            $issued = DB::transaction(function () use ($invitations, $settings, $user, $ttl, $enable): IssuedInvitation {
                $issued = $invitations->issue(Actor::console(), InvitationKind::Recovery, $user, $ttl);
                foreach ($enable as $method) {
                    $settings->set(LoginMethodSettings::key($method), true, Actor::console());
                }

                return $issued;
            });
        } catch (InvalidInvitationRequest) {
            $this->error(sprintf('A recovery invitation is valid for at most %d days.', intdiv(InvitationService::RECOVERY_MAX_HOURS, 24)));

            return self::FAILURE;
        }

        foreach ($enable as $method) {
            $this->info(sprintf('The sign-in with a %s is switched on.', $method->value));
        }
        $this->info(sprintf('Recovery invitation %d for %s, valid until %s:', $issued->invitation->id, $this->describe($user), $issued->invitation->expires_at->toIso8601String()));
        $this->line($issued->url);
        $kept = $review->count($user);
        if ($kept > 0) {
            $this->comment(sprintf('The account keeps what it signs in with and is reached at: passkeys, authenticator app, linked sign-ins, password, recovery codes, address, PGP key (%d). The link removes none of them; its owner is asked to check them.', $kept));
        }
        if ($this->option('mail') === true) {
            $this->reportDelivery($mailer->send($issued, null, null, Actor::console()), 'Whoever opens it gets into this account. Pass it on only to its owner.');
        } else {
            $this->comment('Whoever opens it gets into this account. Pass it on only to its owner.');
        }

        return self::SUCCESS;
    }
}
