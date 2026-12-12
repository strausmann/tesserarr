---
title: Mail
description: Send invitations and recovery links by mail over SMTP or JMAP, PGP/MIME encrypted where the recipient has a key.
---

Tesserarr sends three kinds of mail: invitations, recovery invitations and the links that confirm an account address.
It sends them from **one sending account**, which you set up on the page **Mail settings** (`/settings/mail`, **Mail & PGP** under Administration in the navigation, also linked from the invitation dialog; saving a change asks for a fresh passkey or authenticator code). Mail is optional:
without it, links are passed on by hand and accounts sign in without an address.

Every mail goes through the queue, encrypted (the job holds the recipient and the link). Neither the address nor the
link reaches a log, the audit log or an error message; a failed delivery is logged by its kind and code only.

Tesserarr keeps no copy of a sent mail, but the **mail account does**: over JMAP every mail is filed in the Sent folder
of the sending account, with the recipient's address and, for a recipient without a PGP key, the link in plain text.
Set the retention of that folder in your mail server. A delivery that fails after the mail was handed over may leave it
in the Drafts folder as well, and a delivery the queue retries after a timeout may arrive twice.

## JMAP (recommended)

1. **Find the mail server.** Enter the sender address (for example `tesserarr@example.org`). Tesserarr looks for the
   JMAP session of its domain, in this order:
   - the configuration document `https://ua-auto-config.example.org/.well-known/user-agent-configuration.json`
     (PACC, an IETF draft),
   - the DNS record `_jmap._tcp.example.org` (SRV) and `/.well-known/jmap` on its target,
   - `https://example.org/.well-known/jmap`.

   It follows at most three redirects, https only. A server whose address is in a private network (LAN, VPN, carrier-grade NAT …) is refused until you switch on **Allow mail servers in private networks**. Found nothing? Tick
   **Enter the session address myself** and enter it, for example `https://mail.example.org/jmap/session`.
2. **Sign in with the mail account.** When the server offers it, Tesserarr registers itself as a client and shows a
   **code**. Open the sign-in page of the mail server, sign in as the sending account and enter the code; Tesserarr
   notices it within the interval the server sets. This needs no address of Tesserarr that the mail server can reach, so
   it works behind any reverse proxy or tunnel.

   Other ways, when the server has no code sign-in:
   - **A client the mail server's administrator registered**, with the redirect address the page shows
     (`https://<your instance>/admin/mail/oauth/callback`). Tesserarr uses the authorization code flow with PKCE (S256).
   - **A token or an app password** of the sending account.

   The sign-in must allow sending mail (OAuth scope `urn:ietf:params:oauth:scope:mail`). Without it the server answers
   as if sending did not exist; Tesserarr says so and stores nothing.
3. **Send a test mail.** It goes to the confirmed address of your own account.

Tokens are stored encrypted with the key for personal data (`TESSERARR_PII_KEY`). Tesserarr renews the access token
shortly before it expires, one process at a time: the mail server issues a new refresh token each time and revokes the
whole sign-in when an old one comes back. When the mail server refuses the renewal, the account shows **New sign-in
needed** and no mail goes out until you sign in again. Tesserarr never falls back to another way of sending.

### Example: Stalwart

Stalwart offers all three discovery ways (depending on its configuration and your DNS), registers clients by itself and
offers the code sign-in. Enter the sender address, choose **Sign in with mail account**, open the page it shows and
confirm. The code is valid for a few minutes.

## SMTP

For a mail server without JMAP or a relay in your network: server, port, encryption (STARTTLS on 587, TLS from the start
on 465, or STARTTLS only if offered), user name and password if the server wants them, and the sender. A stored password
is never shown again; leave the field empty to keep it. "If offered" sends a mail in plain text when the server offers no
STARTTLS, but only without a user name: with a sign-in, STARTTLS is required, so the password never travels unencrypted.

## Encryption with PGP

Invitation, recovery and confirmation mail is encrypted as **PGP/MIME** (RFC 3156) when the recipient has a key: the
subject stays readable, the text and the link exist only encrypted.

- People with an account add their own key under **My account** ([Encryption](/tesserarr/using/encryption/)).
- For an invitation to somebody new, paste their public key next to the address in the invitation dialog. The address and
  the key are used for this one mail and are not stored with the invitation.

**Recipients without a PGP key:** choose whether such mail goes out **unencrypted** (the default) or **not at all**.
With **Do not send**, the invitation is still made, the dialog and the command line show the link to pass on, and the
audit log records `mail.withheld_no_key`.

Keys are refused when they cannot encrypt: no encryption subkey, expired, revoked, a private key, or more than one key in
the block. A key that expires after an invitation was queued makes that mail fail instead of going out unencrypted.

A stored key that has expired or was revoked since is noticed before anything is sent: **My account** marks it, a
confirmation link for the account is refused with a hint to replace or remove the key (the audit log records
`email.request` as denied), a recovery invitation shows its link instead of mailing it, and the test mail names the
reason.

## Command line

```shell
php artisan tesserarr:invite --mail=sam@example.org --pgp-key=/tmp/sam.asc
php artisan tesserarr:invite:recovery alice --mail
```

`--mail` sends the link as well; `--pgp-key` names a file with the recipient's public key. A recovery invitation with
`--mail` goes to the confirmed address of the account, encrypted to its key when it has one. The address is never
printed.

## Without the interface

`MAIL_MAILER` chooses another mailer in an emergency, see [Configuration](/tesserarr/install/configuration/): `smtp` with
Laravel's `MAIL_*` variables or `jmap` with `TESSERARR_JMAP_SESSION_URL` and a token or an app password. While it is
set, the mail settings page says so: mail then goes out over that mailer, and the test mail on the page checks the
account set up there, not the mailer that sends.
