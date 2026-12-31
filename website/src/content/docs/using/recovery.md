---
title: Recovery codes
description: Get back in when your phone or your passkey is gone.
---

## Your codes

- When you set up your first second factor (a passkey or the authenticator app), Tesserarr makes **ten recovery
  codes** and shows them **once**. Copy them or download them as a text file, and keep them apart from your phone and
  your passkeys: on paper or in your password manager.
- *My account → Recovery codes* shows how many are left, never a code. **Make new codes** (with a fresh passkey or app
  code) makes all earlier ones invalid and shows the new ones once.
- If the page says the new codes could not be loaded, the earlier ones are already invalid. Choose **Try again**; if the
  codes can no longer be shown, make new ones.

## Using a code

At the second step of the sign-in, or when Tesserarr asks for your second factor, choose **Use a recovery code** and
type one code. Case, spaces and the dash do not matter. Each code works once; the operator sees in the log that one was
used. Make new codes when only a few are left.

**A code lets you in, but it does not replace what you lost.** If your only passkey or your authenticator app is gone,
you cannot add a new one or make new codes: those changes ask for the lost factor. Every further sign-in costs a code.
Ask an operator for a reset **before your codes run out**.

## Lost a factor or everything?

Ask an operator. They remove the lost factor and give you a **recovery invitation**: a link that adds a new sign-in
method to your account. Your shares and history stay.

## What ends when

- When the operator removes a factor, you are signed out everywhere at once. A recovery link without a removed factor
  changes nothing until it is used.
- Using a recovery link signs you out everywhere, ends your "remember me" sign-ins, revokes your API tokens and the
  invitations you issued, and drops an address change waiting for its link.
- A new password signs out your other sessions; the one you change it in stays, and so do your API tokens. An address
  change waiting for its link is dropped, and a sign-in elsewhere that still asks for the second factor starts over.
- A lock signs you out everywhere and drops an address change waiting for its link; unlocking brings neither back.

## What stays after a recovery link

A recovery link removes nothing you signed in with or are reached at:

- your passkeys and the authenticator app,
- your recovery codes,
- your linked sign-ins (OIDC, Plex, portal),
- your password, unless you set a new one with the link,
- your confirmed email address,
- your stored PGP key,
- your shares, your role and your history.

Somebody who had your account may have added or may know one of these. After the recovery, *My account* shows the
notice **This account was recovered** with everything your account has that you did not set up during the recovery or
since, from a sign-in with what you set up: since when and, where recorded, when last used. That includes API tokens made
afterwards. Remove or change what you do not know (your password and your recovery codes included), or choose **I know
all of them**. The notice stays until you have done one of the two. The operator sees how many such entries your account
has when they make the link.

Only you can answer: sign in with exactly what you set up during the recovery (the new password, passkey or linked
sign-in) and confirm with a passkey or authenticator app set up then or since. Without any second factor, the new
password confirms. Another way, also another account at the same provider, or "remember me", cannot answer. While the
notice is open, such a sign-in cannot replace or remove anything (sign-in methods, recovery codes, address, PGP key, API
tokens). It can still set up what the account does not have yet, such as a required second factor; that is then listed.
If what you set up is gone, ask the operator for a new recovery link. You can remove your old password as long as you
have another way to sign in.

If your link does not remove a factor and your account still has one, choose **a new passkey** when you open it. After a
password, or a sign-in provider that does not count as a second factor, Tesserarr asks for the existing factor or a
recovery code, and you tick that you know this before the link is used up.

Are you signed in but stuck at the second factor? Open the link anyway: you can enter the factor, or sign out and
redeem the invitation.
