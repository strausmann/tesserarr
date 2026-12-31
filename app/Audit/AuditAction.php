<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Audit;

/**
 * What the audit log records. The value is the key the log shows next to the
 * description ("role.update"). Later tasks add their actions here.
 */
enum AuditAction: string
{
    case RoleAssigned = 'role.assign';
    case RoleCreated = 'role.create';
    case RoleChanged = 'role.update';
    case RoleDeleted = 'role.delete';
    case UserLocked = 'user.lock';
    case UserUnlocked = 'user.unlock';
    case UserRenamed = 'user.rename';
    // An account removed (ADR-0025): the entry carries the username, which the log shows from then on, and how
    // many invitations, grants, passkeys and API accesses went with it. Never an address.
    case UserRemoved = 'user.removed';
    case SettingChanged = 'setting.update';
    // The account address (task 8a): the request (a link is sent), the
    // confirmation, an address already in use, and an operator releasing a
    // reservation.
    case EmailRequested = 'email.request';
    case EmailConfirmed = 'email.confirm';
    case EmailClaimRejected = 'email.claim_rejected';
    case EmailReservationReleased = 'email.release';
    // The own password (task 9: every change of an account is logged).
    case PasswordChanged = 'user.password';
    case ProfileChanged = 'user.profile';
    // API tokens (task 9): issued (or refused) and revoked. The entry names
    // the token by id and name, never its value.
    case TokenIssued = 'token.issue';
    case TokenRevoked = 'token.revoke';
    // Invitations (task 10): issued (or refused), revoked, redeemed (or
    // refused, with the reason). The entry names the invitation by id, never
    // its token.
    case InvitationIssued = 'invitation.issue';
    case InvitationRevoked = 'invitation.revoke';
    case InvitationRedeemed = 'invitation.redeem';
    // Mail (task 10a): an invitation mail queued (context: encrypted or not),
    // one withheld because the recipient has no key and the policy is
    // `withhold`, the sending account changed, signed in, disconnected or
    // tested, and the own PGP key set or removed. Never an address, a key or
    // a token.
    case InvitationMailed = 'invitation.mail';
    // The queue gave that mail up (context: the reason word).
    case InvitationMailFailed = 'invitation.mail_failed';
    case MailWithheldNoKey = 'mail.withheld_no_key';
    /** The notice about a recovery link (ADR-0030): it went out, or it never will. Withheld for a key: MailWithheldNoKey. */
    case AccountMailSent = 'mail.account_sent';
    case AccountMailFailed = 'mail.account_failed';
    case AccountMailWithdrawn = 'mail.account_withdrawn';
    case MailSettingsChanged = 'mail.update';
    case MailSignInStarted = 'mail.signin';
    case MailConnected = 'mail.connect';
    case MailDisconnected = 'mail.disconnect';
    case MailTested = 'mail.test';
    case PgpKeySet = 'user.pgp_key';
    case PgpKeyRemoved = 'user.pgp_key_remove';
    case PgpHoldReleased = 'user.pgp_hold_release';
    // Task 11 (task review M6): the hourly limit of TOTP codes in the
    // confirmation dialog was reached; logged once an hour per account.
    case ConfirmationThrottled = 'user.confirmation_throttled';
    // Task 11 (operator decision 01.12.2026): the password sign-in of the
    // account paused for the rest of the hour; once per window.
    case SignInPaused = 'user.sign_in_paused';
    // A recovery (ADR-0037): ways to sign in switched off, one allowed again, a switched-off password removed,
    // and the holder having looked through the account.
    case SignInsDisabled = 'user.sign_ins_disabled';
    case SignInAllowed = 'user.sign_in_allowed';
    case PasswordRemoved = 'user.password_removed';
    case RecoveryReviewed = 'user.recovery_reviewed';
    case RecoveryAccepted = 'user.recovery_accepted';

    case RecoveryRejected = 'user.recovery_rejected';
    // Second factors (task 12, Spec 9.3): the own authenticator app set up or
    // removed (its set-up started), a passkey added, renamed or removed, a set of recovery codes made, one
    // recovery code used (every recovery is logged), the challenge refused
    // too often, and an operator removing a factor of another account
    // together with a recovery invitation. Never a code or a secret.
    case TotpSetupStarted = 'user.totp_setup';
    case TotpEnabled = 'user.totp_enable';
    case TotpRemoved = 'user.totp_remove';
    case PasskeyAdded = 'user.passkey_add';
    case PasskeyRemoved = 'user.passkey_remove';
    case PasskeyRenamed = 'user.passkey_rename';
    case RecoveryCodesGenerated = 'user.recovery_codes';
    case RecoveryCodeUsed = 'user.recovery_code_use';
    case FactorReset = 'user.factor_reset';
    // OIDC (task 13): an OIDC identity bound to an existing account through
    // its confirmed address (auto-link, Spec 16.17 a), an auto-link refused
    // because the account has another subject at that provider, and the
    // operator's changes to the providers. Only ids, never an address.
    case IdentityAutoLinked = 'identity.auto_linked';
    case IdentityAutoLinkConflict = 'identity.auto_link_conflict';
    // Task 16: the account holder binds one more sign-in method (an OIDC
    // provider, Plex, the header of a proxy) or lets one go. The entry names
    // the method and the provider id, and the subject only as the first
    // characters of its SHA-256, never as it is.
    case IdentityLinked = 'identity.linked';
    case IdentityUnlinked = 'identity.unlinked';
    // The first second factor of an account without a password, set up with a fresh Plex approval (task 14).
    case MfaBootstrapHeader = 'mfa.bootstrap.header';
    case MfaBootstrapPlex = 'mfa.bootstrap.plex';
    // A sign-in through an auto-linked identity refused because its account
    // lost the own second factor the identity still waits for (task review I1).
    case IdentityAutoLinkRefused = 'identity.auto_link_refused';
    case OidcProviderCreated = 'oidc_provider.create';
    case OidcProviderChanged = 'oidc_provider.update';
    case OidcProviderDeleted = 'oidc_provider.delete';
    // One entry per security setting of a provider that changed, with the old
    // and the new value (issuer, client ID, trust, max_age, auto-link; never the secret).
    case OidcProviderSecurityChanged = 'oidc_provider.security_change';
    // Media shares (task 17): created, renamed, removed. The entry names the
    // share (id and name), never its path.
    case MediaShareCreated = 'media_share.create';
    case MediaShareChanged = 'media_share.update';
    case MediaShareDeleted = 'media_share.delete';
    // The path pairs of the import from Plex (task 22b): remembered, removed. The entry names the
    // connection (slug) and how many pairs it has afterwards, never a path.
    case PlexImportPrefixSet = 'plex_import_prefix.set';
    case PlexImportPrefixRemoved = 'plex_import_prefix.remove';
    // The operator had the folder index of a share read again (task 18a,
    // tesserarr:index:rebuild NAME). Names the share and the mode, never a path.
    case MediaShareReindexed = 'media_share.reindex';
    // Grant rules (task 21): one entry for every rule written, removed or taken
    // up again (bulk action, single removal, tesserarr:grant:set, reactivation of
    // a rule whose folder was lost). Each names the share, the folder path and the
    // audience, so that afterwards it is known who was given or refused which folder.
    case GrantCreated = 'grant.create';
    case GrantDeleted = 'grant.delete';
    case GrantReactivated = 'grant.reactivate';
    // Satellites (task 18): registered, revoked, a probe job sent, every job that
    // ended (done, failed, expired) and a source address locked out after
    // repeated failed token checks. The entries name the satellite by id and
    // name, a job by id and type; never a token, a payload or a result.
    case SatelliteRegistered = 'satellite.register';
    case SatelliteRevoked = 'satellite.revoke';
    case SatelliteProbeSent = 'satellite.probe';
    case SatelliteJobFinished = 'satellite_job.finish';
    case SatelliteAuthThrottled = 'satellite.auth_throttled';
    // Connections (task 19): created, changed, removed, tested, and a Plex
    // connection signed in again. The entry names the connection (name, kind,
    // slug), the fields that changed (by name, never a value) and the state of
    // a test; never an address and never a key.
    case ConnectionCreated = 'connection.create';
    case ConnectionChanged = 'connection.update';
    case ConnectionDeleted = 'connection.delete';
    case ConnectionTested = 'connection.test';
    case ConnectionsTestedAll = 'connection.test_all';
    case ConnectionPlexLinked = 'connection.plex_link';
    // Console work on the whole instance (task 23): the database migrated by
    // `tesserarr:migrate` and the personal data re-encrypted by
    // `tesserarr:pii:rotate`. Entries without a subject; the context holds
    // counts and the name of the backup file, never a value of a row.
    case DatabaseMigrated = 'database.migrate';
    case DatabaseRestored = 'database.restore';
    case PiiRotated = 'pii.rotate';
    // The scheduled prune of the audit log (ADR-0021, audit.retention_days): how many entries went, and the edge.
    // Never an entry's content. Written only when something was deleted.
    case AuditPruned = 'audit.prune';
    // The setup checklist (task 22a): an optional step skipped, the card on the start page hidden and shown
    // again. The context names the step, nothing else.
    case SetupStepSkipped = 'setup.skip';
    case SetupDismissed = 'setup.dismiss';
    case SetupRestored = 'setup.restore';
}
