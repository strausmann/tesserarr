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

If your link does not remove a factor and your account still has one, choose **a new passkey** when you open it. After a
password, or a sign-in provider that does not count as a second factor, Tesserarr asks for the existing factor or a
recovery code, and you tick that you know this before the link is used up.

Are you signed in but stuck at the second factor? Open the link anyway: you can enter the factor, or sign out and
redeem the invitation.

## What a recovery link does to your other sign-ins

Using the link **switches off** every way to sign in that you did not set up with it: your other passkeys as a sign-in,
your linked sign-ins (OIDC, Plex, portal) and your old password. Nothing is deleted. Your authenticator app, recovery
codes, passkeys as a second step, confirmed address and PGP key stay, and so do your shares, role and history.

When your account has a second factor and the link alone does not prove it (a password, or a provider that does not
count as a factor), the old ways stay on until a sign-in with the new way has passed your factor. So a stolen link
without your factor switches nothing off. A password set through the link replaces your old one all the same.

When a recovery link is used, your confirmed address gets a mail: when, which new way to sign in, and what to do if it
was not you (tell your operator at once). It goes to the address and PGP key you had before.

While the new way waits, *My account* offers one answer, confirmed with your passkey or authenticator app.
**That was not me** removes the new password or linked sign-in, signs out every other session, revokes API access and
is logged; it is refused where the account would be left without any way to sign in. Your confirmed address gets a
mail that the new way was thrown away.

If somebody else has a way to sign in and a second factor on your account, they can use **That was not me** against
your recovery, and again against the next link. A new link brings you back only when you set up a **new passkey**
through it, or when your operator **resets the second factors first** and then sends the link. The operator's page of
your account shows when a recovery was thrown away.

While a recovery waits, your address and PGP key cannot be changed or removed, so that these mails reach you.

If the recovery was yours, there is nothing to press: sign in with the new way
and confirm your second factor, and the old ways are switched off. Until then you cannot remove your last second factor.

A link whose sign-in would be refused is not used up: for example a provider that asks for a second factor of your own
when the account has none, or a sign-in method that has been switched off. Open the link again, at once, and choose
another way.

Under *My account*, **This account was recovered** lists what is switched off. Choose **Allow again** for what you know
and **Remove** for the rest, both with a fresh confirmation (without a second factor: your new password or a fresh
sign-in at your provider). Removing deletes the block: where automatic linking is on, the same provider account can be
linked again. Leaving it switched off prevents that. Also check your passkeys, app, address and PGP key there. **Checked** closes the notice once
nothing is switched off.
