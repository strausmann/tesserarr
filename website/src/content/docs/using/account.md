---
title: Your account
description: Passkeys, the second factor, recovery codes and your own API tokens.
---

- **Passkeys.** A passkey with user verification counts as two factors on its own.
  An account holds at most 20 passkeys that work.
- **Second factor.** You can add a passkey or an authenticator app (TOTP) at any time, and have to when the operator
  requires it. Once your account has one, Tesserarr asks for it at every sign-in, unless you signed in with a passkey
  or through a provider the operator trusts for it.
- **Authenticator app.** *Set up anew* replaces it once the first code of the new one is confirmed; until then the
  old one keeps working. *Remove* is refused while it is your last second factor and your account needs one. Every
  set-up shows a new key: if you close it before entering the code, start again and remove the unused entry from your app.
  A started set-up is also dropped by a new password, a lock, a recovery or a factor reset.
- **Recovery codes.** Ten codes, made with your first second factor, shown once, each valid once. Creating a new set
  voids the old one; see [recovery codes](/tesserarr/using/recovery/).
- **Security changes** (a new passkey, a new factor) need a fresh passkey or TOTP confirmation, not only the password.
- **API tokens** for your own scripts or arr apps: each token carries only the permissions you pick, never more than
  you have yourself, and can be revoked at any time.
- **Email address.** Optional, under *My account*. It counts once you open the link sent to it (valid for 60 minutes);
  until then you sign in with your username. If a sign-in provider gave Tesserarr your address, the page offers it.
  Changing a confirmed address comes with the confirmation by second factor.
- **Your activity.** *My account* lists what you did and what was done to your account.

**Status:** the account page arrives with 0.1.0.
