---
title: Invitations
description: Invite friends, revoke an invitation and restore access to an existing account.
---

Every account starts with an invitation (decision record 0004). You create one in the web interface, with `artisan` or
through the API, and hand the link on however you like, or let Tesserarr send it by mail ([Mail](/tesserarr/admin/mail/)), PGP/MIME encrypted when you add the recipient's key.

- An invitation works **once**, for a limited time (seven days by default, the general setting "Validity of new invitations"),
  and can be revoked until it is used.
- Only its hash is stored, so a leaked database reveals no usable link. The link is shown once, when it is made.
- The token sits after the `#` of the link (`/invite#…`). Browsers never send that part, so it ends up in no access log,
  no referrer and no browser history entry of the server.
- Only someone who holds the permissions a new account gets (those of the role "User") may make an access invitation,
  and this is checked again when the link is redeemed: a link made by an account that has since been locked, deleted or
  demoted makes no account any more. Links made with `artisan` are not tied to an account.
- Two people redeeming the same link at once: exactly one succeeds. The same person redeeming two links at once gets one
  account, and the second link stays unused.
- **Open links end with what they rest on.** Locking an account revokes every open link it issued and every recovery
  link made for it; unlocking brings none back. A change of role (of the account, or of what its role may do) revokes
  the open invitations the account could no longer issue. Revoking an API token can revoke the invitations made with
  it, too: a box in the web interface, `tesserarr:token:revoke --revoke-invitations` on the command line. For your own
  token that needs no permission; for another account's it needs `invitations.revoke`. The
  confirmation says how many links that ends.
- A **recovery invitation** binds a new sign-in method to an **existing** account. Role, grants, quotas, the audit trail
  and the Syncthing link stay. It does **not** remove a second factor: when a device that was the second factor is lost,
  use [remove factor and issue recovery invitation](/tesserarr/admin/mfa-and-recovery/#when-someone-lost-their-device)
  instead. While the account still has a factor, the redemption page offers a new passkey first, which counts as proof
  on its own. A password, and a sign-in provider whose sign-in does not count as a second factor, need an extra tick,
  because Tesserarr then asks for the existing factor or a recovery code,
  and the link is not used up without the tick. Use the plain invitation when the ways to sign in are lost and no factor
  is in the way, or when a new passkey will do. It is valid for one day (three at
  most), and when it is redeemed Tesserarr checks again that whoever made it may still do so: that account must still
  exist, be unlocked, hold the permissions to make it and every permission the target account holds by then, and the
  target account itself must not be locked. The permission to make one is therefore a matter of trust: whoever holds
  the link gets the whole account, including every folder shared with it.

Invitations that ended 90 days ago (expired, revoked or redeemed) are deleted once a day; the audit log keeps what
happened to them. The invitation an existing account came from stays.

## In the web interface

Under **Users** the section "Open invitations" lists every invitation nobody has redeemed yet, with its note, how long
it stays valid and who made it. **Invite** asks for a note (to recognise it later) and the validity (one, seven or 30
days), then shows the link once with a button to copy it. Open an invitation to see its details or revoke it.

A recovery invitation is made on the detail page of the account, under "Sign-in methods". It needs the permissions
"Create invitations" and "Manage users", and only someone who holds every permission of that account may make one: the
link is a way into it. Making one asks for a fresh passkey or authenticator code. Nobody makes one for their own
account, and an API token makes none. An account has one open recovery link at a time: a newer one, a factor reset, a
redemption and a change of the account's address revoke the older ones. An owner with a confirmed address is told by
mail that a link was issued, without the link. Redeeming it signs the account out everywhere, ends its "remember me"
sign-ins, revokes its API tokens and every open invitation it issued (the recovery section says how many), and drops an
address change still waiting for its link.

## With artisan

```sh
php artisan tesserarr:invite [--days=7] [--note="For Sam"]
php artisan tesserarr:invite:revoke 12
php artisan tesserarr:invite:recovery sam [--days=1]
```

`tesserarr:invite` is also how the first invitation is made on a fresh instance; there is no endpoint that makes one
without an account. Each command prints the id of the invitation and its link.

## Through the API

`POST /api/v1/invitations` with a token that carries `invitations.create` (the token preset "Create invitations") makes
an invitation and answers `201` with `id`, `url` and `expires_at`. Optional fields: `days` (1 to 90) and `note`.
`DELETE /api/v1/invitations/{id}` with `invitations.revoke` revokes one. The API reference lists both. A token makes no
recovery invitation, and may make 30 invitations a minute, the same limit as the web interface.

## In the audit log

Every invitation made, revoked or redeemed is in the audit log. A redemption names the account, the identity, the
sign-in method, the time and the source address. A link that cannot be used (unknown, used, revoked, expired) gets the
same answer for every reason. A link that is already unusable when it is opened leaves no entry. A later refusal, while
a password or passkey redemption is under way, is in the log with its reason, but without an account. A redemption
through OIDC, Plex or the header sign-in that is refused leaves no entry.

**Status:** invitations arrive with 0.1.0. The sign-in methods that redeem them (password and passkey, OIDC, Plex, the
header of a forward-auth proxy) are switched on one by one in the same release.

## Check it

```bash
docker compose exec web php artisan tesserarr:invite --note Alex --days 3
```

```text
Invitation 2, valid until 2027-01-01T22:32:27+00:00. It can be redeemed once:
https://media.example.org/invite#<token>
The link is shown only now. Pass it on in a way you trust.
```

`tesserarr:invite:revoke 2` takes it back: `Invitation 2 revoked: its link no longer works.`
