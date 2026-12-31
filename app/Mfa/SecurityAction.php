<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

/**
 * The changes that need a fresh second factor of the signed-in account
 * (Spec, "Bestätigung von Sicherheitsänderungen", 24.11.2026): one
 * ConfirmationProof is valid for exactly one of them.
 *
 * Mail settings (task 10a carry-over) and the PGP key (task 10a) are on the
 * list too: the first decides through which account the instance sends
 * invitations and recovery links, the second whether mail to the account is
 * encrypted. Both change where security mail goes or who can read it.
 */
enum SecurityAction: string
{
    case AddPasskey = 'add_passkey';
    case RemovePasskey = 'remove_passkey';
    case RenamePasskey = 'rename_passkey';
    case ChangePassword = 'change_password';
    case SetupTotp = 'setup_totp';
    case RemoveTotp = 'remove_totp';
    case RegenerateRecoveryCodes = 'regenerate_recovery_codes';
    case LinkIdentity = 'link_identity';
    case ChangeEmail = 'change_email';
    // An operator enters the address of an account (ADR-0030): where its mail goes from then on.
    case AccountEmail = 'account_email';
    case IssueToken = 'issue_token';
    case MailSettings = 'mail_settings';
    case PgpKey = 'pgp_key';
    // Task 13 (security review): an OIDC provider decides who may sign in to
    // which account and how far its second factor counts. Adding one and
    // changing its issuer, client, trust, freshness or auto-link need a proof.
    case OidcProvider = 'oidc_provider';
    // Task 14: switching Plex sign-in on, and how far its second factor counts.
    case PlexSignIn = 'plex_sign_in';
    // Task 15: switching the header sign-in on, and how far its second factor counts.
    case HeaderSignIn = 'header_sign_in';
    // Task 19: a connection through a satellite sends the satellite's own key to its address; creating one,
    // moving one to a satellite or re-addressing one needs a proof.
    case SatelliteConnection = 'satellite_connection';
    // Task 19 (review I1): a stored key or token is sent to the address of its connection; pointing it at
    // another scheme, host, port or path needs a proof.
    case ConnectionAddress = 'connection_address';
    // Removing an account for good (issue #284, ADR-0025).
    case RemoveAccount = 'remove_account';
    // ADR-0030. A recovery link and a factor reset are a way into another account.
    case RecoveryLink = 'recovery_link';
    case ResetFactors = 'reset_factors';
    // Giving a role, changing what one may do, making one with administrative permissions.
    case ChangeRole = 'change_role';
    // Switching "second factor for everybody" off.
    case MfaPolicy = 'mfa_policy';
    // ADR-0037: allowing a sign-in a recovery switched off, or removing it.
    case AllowSignIn = 'allow_sign_in';
    // ADR-0037: accepting or rejecting the new way a recovery noted. Only a factor the account has confirms it.
    case AnswerRecovery = 'answer_recovery';

    /**
     * Setting up the first second factor: what an account without any second
     * factor may confirm with its password (ProofKind::PasswordBootstrap) or a
     * fresh upstream sign-in. Allowing a switched-off sign-in counts as one:
     * nobody has to set up a factor first for it (ADR-0037).
     */
    public function setsUpAFirstFactor(): bool
    {
        return in_array($this, [self::AddPasskey, self::SetupTotp, self::AllowSignIn], true);
    }
}
