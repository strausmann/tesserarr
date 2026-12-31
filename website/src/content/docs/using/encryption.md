---
title: Encryption
description: Add your PGP public key so that mail from the instance reaches you encrypted.
---

Under **My account → Encryption** you can add your **PGP public key**. Mail from the instance to you (a recovery link,
the link that confirms your address) is then encrypted as PGP/MIME: your mail program decrypts it with your private key,
and nobody on the way can read the link.

1. Export your public key in ASCII form, from your mail program or with `gpg --armor --export you@example.org`.
2. Paste the whole block, from `-----BEGIN PGP PUBLIC KEY BLOCK-----` to the end line, and save it.
3. The page shows the key's **fingerprint** in groups of four. Compare it with the fingerprint your mail program shows.

Only a key that can encrypt is accepted: one key, with an encryption subkey, not expired and not revoked. Never paste a
private key; the page refuses it.

The key holds your address, so it is stored encrypted and never shown again; replace it by pasting a new one, or remove
it. Without a key, the operator decides whether mail goes to you unencrypted or not at all. With "not at all" you add
the key first (which needs a passkey or an authenticator app) and then your address.
