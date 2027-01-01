---
title: MFA and recovery
description: Require a second factor, and get someone back in who lost theirs.
---

## Who needs a second factor

- **Every account with an administrative permission, always.** That is every permission except browsing the catalogue
  (`catalog.browse`) and the own API tokens (`tokens.manage_own`). The built-in role *operator* holds all of them; a
  custom role with a single one of them, say `audit.view`, counts the same. The rule cannot be switched off.
- **Everybody**, when you switch on *Second factor required for everybody* under *Settings → Sign-in*. Switching it off
  asks for a fresh passkey or authenticator code. The change is
  written to the [audit log](/tesserarr/admin/audit-log/).

**A factor an account has is always asked for.** An account with a confirmed authenticator app or a passkey has to
prove it at every sign-in, also when nothing above makes a factor mandatory for it and the person set it up by choice.
The only exceptions are the ones below: a passkey sign-in, an upstream sign-in its method trusts, and a recovery
invitation redeemed with a new passkey (that passkey is the proof, and the earlier factor stays on the account). An account
without a factor that needs none is never asked.

## What counts as a second factor

- A **passkey** sign-in with user verification counts on its own.
- A **password** sign-in counts once the account proved its passkey, its authenticator app (TOTP) or a recovery code
  in the same session.
- An **upstream sign-in** (OIDC, Plex, the header) follows the trust setting of that method: ask for the own factor
  (the default), trust the upstream sign-in, or (OIDC only) trust it when the ID token of this sign-in proves a second
  factor. Trust never applies to an account with an administrative permission.
- The first sign-ins through an OIDC identity bound by [automatic assignment](/tesserarr/admin/login-methods/#automatic-assignment-by-the-confirmed-address)
  count only with the account's own factor, until it was proven once.
- A "remember me" sign-in starts without a second factor: an account that has or needs one is asked for it again.
- Removing a passkey or the authenticator app ends every "remember me" sign-in of the account. The browser that
  removes it keeps its own, where it had one; open sessions stay.

## The door

An account that has or needs a second factor, and has proven none in its session, reaches no page and no request of the
interface. That holds for a session which is already open, too: after an update from an earlier build, such a session
is asked once at its next request. API tokens are not affected. The pages behind a confirmation link and an invitation
link stay open, because the link is their proof. A page that is already open is not left by itself: it shows a dialog
("Second factor needed"), and "Continue" leads to the factor and back to the same page. Saving or any other button shows it
every time; requests the page sends on its own show it once. On the invitation page the two ways on appear instead: the
factor, or signing out.

- Without any factor yet it lands on *Set up a second factor*: a passkey or the authenticator app, confirmed with its
  password (the one change the password alone may confirm).
- An account without a password (OIDC only) confirms that set-up with its fresh OIDC sign-in instead, once, within
  five minutes ([accounts without a password](/tesserarr/admin/login-methods/#accounts-without-a-password)).
- With a factor it lands on *Second factor*: a passkey of the account, the code of the app, or a recovery code.

Requests of the interface API answer `403` with `{"error": "mfa_required", "next": "enroll"}` (or `"challenge"`).
Signing out always works. An account that needs a second factor cannot remove its last one itself; it sets up the
other first. A factor set up by choice can be removed at any time; after the last one, the account is not asked any
more.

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
| Authenticator app (TOTP), also one being set up | The secret is stored encrypted | The account sets the app up again (a new secret), or removes it; a set-up that was begun and not finished counts too |
| Client secret of an OIDC provider | Stored encrypted | You save the provider again with the secret field filled. Until then sign-in at that provider fails once the old key is gone |
| API key of a connection | Stored encrypted | You save the connection again with the key; the column `connections.api_key_set_at` says when each was written |
| Mails and other jobs waiting in the queue (`jobs`, `failed_jobs`) | They are encrypted when queued | They are sent or deleted; a job that cannot be read fails. Let the queue run empty and clear `failed_jobs` before the old key goes |

**There is no command that re-encrypts these.** `tesserarr:pii:rotate` handles only the personal data keys
(`TESSERARR_PII_KEY`, `TESSERARR_BLIND_INDEX_KEY`, the mail account too), not `APP_KEY`. Passkeys are not affected by a
change of `APP_KEY`: they are checked against the handle stored with them.

**The old key may leave `APP_PREVIOUS_KEYS` only when nothing depends on it any more.** Removed earlier, the recovery
codes of those accounts stop working, their app secrets cannot be read, the provider and the connection stop working, and
queued mails fail. A person without a working factor then needs an operator to [reset the factor](#when-someone-lost-their-device).

**How to check.** There is no report, but the tables carry the dates. `<t>` is the time you started with the new key.
Confirming an authenticator app encrypts its secret again with the current key, so the date of the confirmation says which
key holds it; a set-up that was begun and not confirmed still holds the old one and is found separately:

```sql
-- accounts with recovery codes made before <t>
select count(distinct user_id) from recovery_codes where created_at < '<t>';
-- accounts whose authenticator app was confirmed before <t>, or whose set-up was begun and not confirmed
select count(*) from users where two_factor_confirmed_at < '<t>'
   or (two_factor_secret is not null and two_factor_confirmed_at is null)
   or two_factor_pending_secret is not null;
-- connections whose key was written before <t>
select count(*) from connections where api_key_set_at < '<t>';
-- queued and failed jobs
select (select count(*) from jobs) + (select count(*) from failed_jobs);
```

All of them must be 0. OIDC client secrets have no such date: save each provider once, or keep the old key.

## When someone lost their device

On the user's detail page, under *Second factor (MFA)*: **Remove factor and issue recovery invitation**. It asks for a
fresh passkey or authenticator code. You choose the
authenticator app, one passkey or all of them. In one step:

1. the factor is removed,
2. a [recovery invitation](/tesserarr/admin/invitations/) for the account is issued (shown once, mailed on request);
   older open recovery links of the account are revoked, and a confirmed address is told that a link was issued,
3. the account is signed out everywhere, its "remember me" sign-ins end,
4. its recovery codes go with its last second factor,
5. what the person had begun and not finished goes too: a set-up of the authenticator app waiting for its first code, an open
   link of a sign-in identity, and an address change waiting for its link (the link is refused afterwards),
6. the reset is logged as `user.factor_reset`, naming the factor and the invitation.

Never one without the other: a factor is only removed together with a recovery invitation. You need `users.manage`,
`invitations.create` and every permission the account holds; a refused reset is logged as denied and changes nothing.
Your own factors you change on *My account*.

**What a reset does not remove.** The password, the passkeys you did not select, the linked sign-in identities (OIDC,
Plex, header), the API tokens, the stored PGP public key and the
confirmed address of the account stay. A used recovery link switches the password and those sign-ins off (see *What a
recovery switches off*), but removes none of them. API tokens stay only until the recovery invitation is used: redeeming it revokes
them. If the account was taken over and not just a device lost, a reset alone is not
enough. Lock the account first (`tesserarr:user:lock`): that signs it out everywhere and revokes its open links. Then:

1. Revoke the account's API tokens (the *API tokens* page lists every account's tokens with `tokens.manage_all`).
2. Check the confirmed address and the PGP key: recovery mail goes to that address, encrypted to that key.
3. Unlock the account and only then reset the factor, choosing all of them, so the recovery link is made after the
   cleanup.
4. Once the person is back in: have them remove identities and passkeys they do not know, replace or remove the PGP
   key under *Encryption*, and set a new password.

The recovery invitation is valid for a limited time and can be revoked: until it is used, the account has no way
back in other than the ones listed above.

## What a recovery switches off

A used recovery link switches off the account's other ways to sign in (ADR-0037): at once when the account has no second
factor or the redemption proves it, otherwise once the new way has passed the factor. Lock a taken-over account first and
remove the factors you do not trust: **a stolen link plus a new passkey gives a full session**, and the holder then needs
a new link from you.

When the link is used, the address confirmed before gets a mail about it, and the account's detail page shows the date for as long
as the log keeps the entry.
The log has the redemption (`invitation.redeem`) and how the mail ended.

While such a recovery waits, a reset of the factors changes what it waits for: once no factor is left, the next sign-in
with the new way switches the others off without one. The reset dialog says when a recovery waits. Reset then only if
you know the recovery is the holder's.

## Give every operator a passkey

After 20 failed attempts in an hour an account's **password** sign-in pauses until the hour is over, and anybody who
knows the user name can cause that. A passkey keeps working during the pause, so every operator should have one (with
user verification it also counts as the second factor).

## In the log

`user.totp_setup`, `user.totp_enable`, `user.totp_remove`, `user.passkey_add`, `user.passkey_rename`,
`user.passkey_remove`, `user.recovery_codes`, `user.recovery_code_use`, `user.factor_reset`. No entry holds a code, a
secret or the name of a passkey.

## Check it

```bash
docker compose exec web php artisan tesserarr:setup:status --user alice
```

```text
second_factor  open            required
mail           open            optional
...
3 of 7 steps handled. Next: second_factor.
```

`second_factor` says `done` once the account has its factor and unused recovery codes.
