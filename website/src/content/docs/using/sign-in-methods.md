---
title: Sign-in methods
description: Connect more than one way to sign in, disconnect one again, and why you always keep one.
---

You can sign in with more than one method: a passkey, a password, one or several OIDC providers, Plex, or the portal
of your operator. All of them lead to the same account. You manage them under *My account*, in *Connected sign-in
methods*.

## Connect another method

1. Open *My account* and pick *Connect with …* for the method you want. Every provider your operator switched on is
   listed once.
2. Tesserarr asks for a passkey or a code from your authenticator app. This proof is only for this change.
3. You go to the provider and sign in there. When you come back, the method is connected. Nobody is signed in a second
   time; you stay in the session you are in.

You need a passkey or an authenticator app for the proof. If you have neither, set one up first. An account that
started with a passkey only can add a provider later this way.

- **Several providers.** You can connect more than one OIDC provider, for example one for home and one for work. Each
  provider can be connected once per account.
- **A method that belongs to someone else.** If that provider account is already connected to another Tesserarr
  account, the connection is refused. The message does not say whose account it is.
- **Take your time, but not too long.** The step from *Connect with …* to your return counts for five minutes. After
  that, start again.

## Disconnect a method

Open the method in the list and choose *Disconnect sign-in method*. Tesserarr asks for the proof again. Your account,
your shares and your log stay as they are; you only lose that way in.

## You always keep one way in

Tesserarr refuses to remove your last way to sign in: not a disconnected provider, and not the last passkey you delete.
If this is your only method, the page says so and the button stays off. Connect another method first.

## What the log shows

*My account* lists every connection and disconnection as `identity.linked` and `identity.unlinked`, with the kind of
method and the provider. The identifier your provider uses for you is not written to the log in full.
