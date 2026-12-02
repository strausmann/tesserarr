---
title: Sign-in methods
description: Which sign-in methods exist, how they bind to accounts and how far an upstream second factor is trusted.
---

You switch each method on or off: passkey, user name and password, OpenID Connect (several providers in parallel), Plex
and the header sign-in of a forward-auth proxy (Authelia, oauth2-proxy and similar, decision record 0010). Every method
signs in an existing account; none creates one (decision record 0004).

**Second factor of an upstream provider.** Per method you choose (decision record 0015):

| Setting | For |
| --- | --- |
| Ask for Tesserarr's own second factor | every method |
| Trust the upstream sign-in | every method |
| Trust it when proven (`amr` in the ID token of this sign-in) | OpenID Connect |

"When proven" reads only the `amr` claim of the current ID token and checks `auth_time` against `max_age`; a missing
claim counts as not proven.

## Password and passkey

Both are on until you switch them off. A switched-off method answers 403 for every name alike, so nobody learns which
accounts exist; the sign-in page and the invitation show only the methods that are on.

- **Password:** the sign-in name is the user name or a **confirmed** account address. Every attempt checks one password
  hash (a placeholder of the same cost when no account matches) and takes at least the sign-in timebox
  (`TESSERARR_SIGN_IN_TIMEBOX_MS`). Limits answered with "too many attempts": 5 a minute for one typed name from one address,
  20 an hour for one typed name, 30 a minute per address. Besides, an account allows 5 attempts a minute from one address
  (a successful sign-in starts that minute over) and 20 failed attempts an hour, across its user name and its address,
  counted before the password is checked; past that it fails like a wrong password, even with the right one, until the
  hour has passed. So the limit of one name never shows which address belongs to it. The first time an hour is used up,
  the audit log notes it and the holder gets a mail (encrypted with their PGP key, if any): password sign-in is paused
  until that time; an account with a passkey is told that it still works. Without a confirmed address there is only the audit entry.
  No limit key contains a name or an address: they are HMACs with the blind index key.
- **Passkey:** user verification is required (fingerprint, face, PIN), the credential is discoverable, so no name is
  typed. Passkeys are bound to `TESSERARR_PASSKEY_RP_ID` (default: the host of `APP_URL`).

## Confirming security changes

Security changes need a fresh second factor of the signed-in account for exactly that change, valid five minutes and
once: adding, renaming or removing a passkey, setting or changing the password, setting up, replacing or removing TOTP,
new recovery codes, changing the confirmed account address, the own PGP key, issuing an API token, and every change of
the mail settings (the sending account, its credentials and the rule for recipients without a key). The mail settings
page itself, the server lookup, the test mail and the steps that finish a sign-in already started need none.

A passkey or a TOTP code confirms; the password only for an account that has neither, and only to set up the first one.
There is no session-wide "confirm password" any more.

## First run

See [First run](/tesserarr/install/first-run/): while no operator exists, the setup code makes the first one.
