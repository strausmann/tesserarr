---
title: Sign in
description: Redeem an invitation and sign in with a passkey, a password or an external provider.
---

An invitation is a link that works once and for a limited time (seven days unless the operator chose otherwise). It
creates your account; there is no other way to get one.

The operator decides which sign-in methods exist. You can have several at once, all on the same account:

| Method | Needs an e-mail address |
| --- | --- |
| Passkey | no |
| User name and password | no |
| OpenID Connect (for example Authentik, Authelia, Keycloak, Entra ID) | the provider's |
| Plex account | the provider's |
| Sign-in by a proxy in front of Tesserarr (forward-auth) | no, the proxy's address is only shown |

An external provider only signs in an account that exists. It never creates one without an invitation.

## Redeeming an invitation

1. Open the link. The page shows who invites you and until when the link is valid.
2. Choose **Let's go**. The invitation is now held for you for ten minutes; nobody else can use it meanwhile.
3. Choose how you sign in:
   - **Passkey** (recommended): pick a user name, then confirm with your fingerprint, face or the device PIN. Your
     account has no password at all.
   - **User name and password**: pick a user name and a password.
   - **Sign in with Plex** (when the operator switched it on): approve the sign-in at plex.tv. Your account is tied to
     your Plex account number, so renaming yourself at Plex changes nothing here.
     Approve only a code you started yourself: whoever approves somebody else's code signs that person in.
   - **Continue with your portal sign-in** (when the operator switched it on): you are already signed in at the portal in
     front of Tesserarr; the button takes the invitation along to it. Your account is tied to the identifier the portal
     sends for you.
4. You are signed in.

If you take longer than ten minutes, nothing is created: open the link again. A link can be held like this five times.

## Signing in

- **Sign in with passkey** comes first: it needs no name and counts as a second factor on its own.
- Or enter your **user name or e-mail** and your password. The e-mail works only once you confirmed it on your
  account page; until then use the user name. Upper and lower case do not matter in the user name.
- A failed sign-in says only that it failed, never whether the name exists. After five attempts in a minute for one
  name from one address (20 an hour for one name, 30 a minute from one address) you wait a moment.
- Your account also counts for itself, whether you type your user name or your e-mail. From one address five tries a
  minute are checked; after that even the right password fails until the minute is over, and a successful sign-in starts
  that count again. After 20 failed tries on your account within one clock hour, from any address, sign-in with a
  password pauses until the hour is over. You get a mail saying until when if your account has a confirmed address. A
  passkey, if you have one, still works.
- If your account has a second factor (an authenticator app or a passkey), Tesserarr asks for it after every other way
  of signing in, also after "remember me". Use the passkey, the code of the app or a
  [recovery code](/tesserarr/using/recovery/). A provider the operator trusts for the second factor is not followed by
  this question, unless your account administers the instance.
- When you remove a passkey or the authenticator app, "remember me" ends on your other devices. The browser you
  remove it in keeps its own.

On a phone, **Sign in with username** opens the password form.

If the operator set up OpenID Connect providers, each has its own button, **Sign in with …**, below the form; the
invitation page shows the same buttons to redeem an invitation with that provider. Without an account and without an
invitation, the sign-in only says that there is no account yet. Has your account no password and no second factor
yet, you set one up right after such a sign-in: the confirmation offers **Confirm with this sign-in** for five minutes.

## Passkeys and the address of the instance

A passkey belongs to one address (the host the operator configured). Opened under another one, for example by its IP
address, the browser refuses, and the page tells you the address where passkeys work.

## Confirming a security change

Adding or removing a passkey, changing your password, your confirmed e-mail address or your PGP key, setting up or
removing the authenticator app and issuing an API token each ask for a fresh confirmation: **Confirm with passkey**,
or a code from your authenticator app. It is valid for that one change and five minutes. Only an account that has
neither a passkey nor an authenticator app yet confirms with its password, and only to set up its first one or, while
it also has no confirmed address, to add its first PGP key.

A passkey registration that is refused at its last step (for example a name that is too long) ends the confirmed
change: confirm again for the next try.

If the password form is refused (for example a wrong current password), the confirmation stays for the corrected try;
other changes use it up with the attempt. An account
made with a passkey sets its first password in the security settings: the confirmation replaces the current password.
Codes from the authenticator app, the password in the confirmation dialog and the current password in the password form
share one limit of 5 a minute and 20 an hour; reaching the hour is logged.
