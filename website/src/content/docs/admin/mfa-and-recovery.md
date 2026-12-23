---
title: MFA and recovery
description: Require a second factor, and get someone back in who lost theirs.
---

## Who needs a second factor

- **Every account with an administrative permission, always.** That is every permission except browsing the catalogue
  (`catalog.browse`) and the own API tokens (`tokens.manage_own`). The built-in role *operator* holds all of them; a
  custom role with a single one of them, say `audit.view`, counts the same. The rule cannot be switched off.
- **Everybody**, when you switch on *Second factor required for everybody* under *Settings → Sign-in*. The change is
  written to the [audit log](/tesserarr/admin/audit-log/).

## What counts as a second factor

- A **passkey** sign-in with user verification counts on its own.
- A **password** sign-in counts once the account proved its passkey, its authenticator app (TOTP) or a recovery code
  in the same session.
- An **upstream sign-in** (OIDC, Plex, the header) follows the trust setting of that method: ask for the own factor
  (the default), trust the upstream sign-in, or (OIDC only) trust it when the ID token of this sign-in proves a second
  factor.
- The first sign-ins through an OIDC identity bound by [automatic assignment](/tesserarr/admin/login-methods/#automatic-assignment-by-the-confirmed-address)
  count only with the account's own factor, until it was proven once.
- A "remember me" sign-in starts without a second factor: an account that needs one is asked for it again.

## The door

An account that needs a second factor and has none in its session reaches no page and no request of the interface:

- Without any factor yet it lands on *Set up a second factor*: a passkey or the authenticator app, confirmed with its
  password (the one change the password alone may confirm).
- An account without a password (OIDC only) confirms that set-up with its fresh OIDC sign-in instead, once, within
  five minutes ([accounts without a password](/tesserarr/admin/login-methods/#accounts-without-a-password)).
- With a factor it lands on *Second factor*: a passkey of the account, the code of the app, or a recovery code.

Requests of the interface API answer `403` with `{"error": "mfa_required", "next": "enroll"}` (or `"challenge"`).
Signing out always works. An account that needs a second factor cannot remove its last one itself; it sets up the
other first.

## Recovery codes

- Ten per account, in the form `xxxxx-xxxxx`, made with the first second factor and shown **once**. *Make new codes*
  on *My account* (with a fresh second factor) makes the old ones invalid.
- Stored as a keyed hash (HMAC-SHA256 with a key derived from `APP_KEY`), never in clear text. A key rotated with
  `APP_PREVIOUS_KEYS` keeps them working; **replacing `APP_KEY` without it makes every recovery code unusable**.
- Each code works once, in place of the second factor, at the sign-in or at the door. Every use is logged.
- They go with the last second factor of the account.

## When an old key may leave `APP_PREVIOUS_KEYS`

Changing `APP_KEY` is gentle only while the old key stays in `APP_PREVIOUS_KEYS`. Tesserarr reads with the new key and
then with each old one, and always writes with the new one. Some values are **not moved by themselves**:

| What | Why it stays under the old key | When it is under the new key |
| --- | --- | --- |
| Recovery codes | Stored as a keyed hash; the code itself is unknown once it was shown, so nobody can re-key it | The account makes new codes (*Make new codes* on *My account*) |
| Authenticator app (TOTP) | The secret is stored encrypted | The account sets up the app again (a new secret), or removes it |
| Client secret of an OIDC provider, API key of a connection | Stored encrypted | You save the provider or connection again with the secret field filled |

**There is no command that re-encrypts these.** `tesserarr:pii:rotate` handles only the personal data keys
(`TESSERARR_PII_KEY`, `TESSERARR_BLIND_INDEX_KEY`), not `APP_KEY`.

**The old key may leave `APP_PREVIOUS_KEYS` only when nothing depends on it any more:** every account with a second
factor has made new recovery codes and, if it uses an authenticator app, set the app up again after the new key came
into use, and the provider secrets and connection keys were saved again. Removing it earlier makes the recovery codes
of those accounts unusable and their app secrets unreadable; such an account then needs an operator to
[reset the factor](#when-someone-lost-their-device).

**How to check.** There is no report, but the tables carry the dates. With `<t>` the time you started with the new key,
plus a day of margin (an app whose set-up began before `<t>` and was confirmed after it is still old):

```sql
-- accounts with recovery codes made before <t>
select count(distinct user_id) from recovery_codes where created_at < '<t>';
-- accounts whose authenticator app was confirmed before <t>
select count(*) from users where two_factor_confirmed_at < '<t>';
```

Both must be 0. Provider secrets and connection keys have no such date: save each once, or keep the old key.

## When someone lost their device

On the user's detail page, under *Second factor (MFA)*: **Remove factor and issue recovery invitation**. You choose the
authenticator app, one passkey or all of them. In one step:

1. the factor is removed,
2. a [recovery invitation](/tesserarr/admin/invitations/) for the account is issued (shown once, mailed on request),
3. the account is signed out everywhere, its "remember me" sign-ins end,
4. its recovery codes go with its last second factor,
5. the reset is logged as `user.factor_reset`, naming the factor and the invitation.

Never one without the other: a factor is only removed together with a recovery invitation. You need `users.manage`,
`invitations.create` and every permission the account holds; a refused reset is logged as denied and changes nothing.
Your own factors you change on *My account*.

## In the log

`user.totp_setup`, `user.totp_enable`, `user.totp_remove`, `user.passkey_add`, `user.passkey_rename`,
`user.passkey_remove`, `user.recovery_codes`, `user.recovery_code_use`, `user.factor_reset`. No entry holds a code, a
secret or the name of a passkey.
