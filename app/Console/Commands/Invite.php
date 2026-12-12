<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Console\Commands\Concerns\MailsInvitations;
use App\Console\Commands\Concerns\ReadsInvitationDays;
use App\Invitations\InvalidInvitationRequest;
use App\Invitations\InvitationService;
use App\Mail\InvalidRecipientKey;
use App\Mail\InvitationMailer;
use App\Mail\RecipientKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Issues an access invitation from the console and prints its link. The link
 * is shown once and is the only copy; the operator passes it on in a way
 * they trust. With --mail it is also sent to that address (task 10a),
 * PGP/MIME encrypted with the key in the file named by --pgp-key.
 */
final class Invite extends Command
{
    use MailsInvitations, ReadsInvitationDays;

    protected $signature = 'tesserarr:invite
        {--days= : how many days the link stays valid (default: the general setting, 7)}
        {--note= : a label to recognise the invitation by, such as a name (at most 100 characters)}
        {--mail= : also send the link to this address (it is not stored with the invitation)}
        {--pgp-key= : a file with the recipient\'s armored OpenPGP public key, to encrypt the mail}';

    protected $description = 'Invite somebody: prints a link that makes one new account';

    public function handle(InvitationService $invitations, InvitationMailer $mailer): int
    {
        [$valid, $ttl] = $this->invitationDays();
        if (! $valid) {
            return self::FAILURE;
        }
        [$recipientValid, $email, $key] = $this->recipient();
        if (! $recipientValid) {
            return self::FAILURE;
        }

        $note = $this->option('note');

        try {
            $issued = $invitations->issue(Actor::console(), ttl: $ttl, note: is_string($note) ? $note : null);
        } catch (InvalidInvitationRequest) {
            $this->error('--note takes at most 100 characters and no control characters.');

            return self::FAILURE;
        }

        $this->info(sprintf('Invitation %d, valid until %s. It can be redeemed once:', $issued->invitation->id, $issued->invitation->expires_at->toIso8601String()));
        $this->line($issued->url);
        $this->reportDelivery($mailer->send($issued, $email, $key, Actor::console()));

        return self::SUCCESS;
    }

    /** @return array{0: bool, 1: string|null, 2: RecipientKey|null} valid, address, key */
    private function recipient(): array
    {
        $email = $this->option('mail');
        $file = $this->option('pgp-key');
        $email = is_string($email) && $email !== '' ? $email : null;
        $file = is_string($file) && $file !== '' ? $file : null;

        if ($email !== null && Validator::make(['email' => $email], ['email' => ['email:rfc', 'max:254']])->fails()) {
            $this->error('--mail is not an email address.');

            return [false, null, null];
        }
        if ($file === null) {
            return [true, $email, null];
        }
        if ($email === null) {
            $this->error('--pgp-key needs --mail.');

            return [false, null, null];
        }

        $armored = is_file($file) && is_readable($file) ? file_get_contents($file, length: RecipientKey::MAX_BYTES + 1) : false;
        if ($armored === false) {
            $this->error('--pgp-key: the file cannot be read.');

            return [false, null, null];
        }
        try {
            return [true, $email, RecipientKey::fromArmored($armored)];
        } catch (InvalidRecipientKey $invalid) {
            $this->error(sprintf('--pgp-key: the key cannot be used for encryption (%s).', $invalid->reason));

            return [false, null, null];
        }
    }
}
