---
title: Users
description: Accounts, usernames, contact addresses, roles, locking and removing an account.
---

Every person who uses Tesserarr has one account. New accounts come in through an
[invitation](/tesserarr/admin/invitations/) only.

## Username and addresses

- **Username.** The name you sign in with: 3 to 64 characters, lower case, letters, digits, dot, underscore and dash. A
  username never contains `@`, so it cannot be mistaken for an e-mail address. `Max` and `max` are the same name.
  Everyone can change their own username under *Account*; the change is logged.
  A new username carries no accent mark of another writing, and one that differs from an existing name by accents alone
  (`josé` next to `jose`) counts as taken. Accounts that already have such a name keep it.
  Some writings allow two ways to type what looks the same; Tesserarr stores the one Unicode prefers, and signing in
  works with either.
- **Display name.** The name others see. Emoji and the joiners a script needs are fine; control characters and other
  invisible characters are refused.
- **Account address.** Optional. It counts once its owner opened the link sent to it, and it is unique: one address,
  one account. It is encrypted at rest. An operator can enter one on the user's page (*Save and send confirmation
  link*), with a fresh confirmation by second factor; see [Personal data](/tesserarr/admin/privacy/) for the rules.
- **Address at the provider.** When someone signs in through a provider (OIDC, Plex), Tesserarr keeps the address the
  provider reported with that sign-in method. The user's page shows it separately from the account address. It is not
  unique, and no sign-in changes the account address.

When a provider sends an e-mail-shaped name (for example the user principal name of Entra ID), Tesserarr proposes a
username from the part before the `@` and numbers it when the name is taken: `bob`, `bob2`.

## The list on a phone

The user list, the roles matrix, the audit log, the media shares, the satellites, the API tokens and the open invitations
are one kind of list. On a wide screen it is a table. On a phone it is a stack of cards: the name at the top, the other
columns as labelled lines under it, and an arrow at the end that opens the item. Several actions of a row fold into one
**More actions** button that opens a short menu with the actions written out; one action stays a button of its own.
Nothing scrolls sideways and no word is cut in the middle.

The user list shows only what you need to find someone: the name, the username, the role, how they sign in and whether
the account is locked. It shows 25 accounts to a page; *Previous page* and *Next page* below the list move on. A row is
a link: it opens the page of the account, where the role, the addresses, the second factors and the lock are. A way to
sign in that the account has set up but that is switched off on this installation reads *Switched off* there, not
*Active*. The audit
log on a phone shows each entry as a short card: what happened in bold, below it who did it, where from and when, and
the details on request.

## Roles

An account has one role. Change it on the user's page (*Role* section) or on the command line:

```bash
php artisan tesserarr:role:assign bob operator
```

The command names the account it changed, for example `Bob, bob (id 7)`. The change applies to the next request of that
person; no new sign-in is needed. See [Roles and tokens](/tesserarr/admin/roles-and-tokens/) for what each role may do.

The first operator: once the first invitation is redeemed, give that account the role `operator` with the command above.

## Locking an account

A locked account is signed out on its next request, cannot sign in and its tokens stop working. A request of it that
is still running when the lock or a recovery takes effect changes nothing. Its data stays. The
lock also ends every session and "remember me" sign-in for good (unlocking restores none) and revokes the open links the
account issued or that were made for it; the question before the lock says how many. An address change waiting for its
link and a sign-in method being linked are dropped, too. Giving, changing or deleting a role asks for
a fresh passkey or authenticator code and revokes the open invitations the account could no longer issue. On the
user's page the lock is in the danger zone at the end; Tesserarr asks once before it locks.

```bash
php artisan tesserarr:user:lock bob
php artisan tesserarr:user:unlock bob
```

The last active operator cannot be locked, demoted or removed. Lock or demote someone only with the permissions they
hold yourself: an account can never change an account that can do more than it can. Nobody can lock their own account
in the web interface.

The user's page offers only what you may do with that account. Where the server would refuse, the page says why instead
of showing the button: the account holds permissions yours lacks, it is the last operator, or a recovery invitation
needs the permission to issue invitations.

## Removing an account

On the user's page, *Remove user* in the danger zone deletes an account for good. It needs the permission to manage users
and a fresh second factor, and Tesserarr first says what goes:

- the account with its email address, ways to sign in, sessions, second factors, role, API tokens and individual shares;
  access ends at once (for an open live connection, see below);
- every open invitation the account had issued is revoked;
- mail still waiting for the account is dropped.

What stays: entries in the [audit log](/tesserarr/admin/audit-log/) name the account as `bob (removed)`, and an accepted
invitation stays without its note and address. A removal cannot be undone here; a backup taken before still holds the
account, and [restoring it](/tesserarr/admin/backups-and-upgrades/) brings the account back with its access.

**Open live connections.** Pages that update by themselves keep a connection open. A removal, a lock, a change of role
and a removed second factor close it right away. Should that call not arrive, the live server closes it at its next
check, within about 30 seconds. When the database does not answer (it is stopped, hangs, or a table stays locked), the
live server keeps running and keeps the connections; after two minutes without an answer (at the latest about two and a
half) it closes every open connection. New live connections are refused while the database does not answer.

Nobody removes their own account, the last active operator, or an account that may do more than they may. Lock an
account when you only want to keep someone out for a while.

Every change on this page is written to the [audit log](/tesserarr/admin/audit-log/).

## Check it

Lock and unlock work without the interface, too. The last active operator cannot be locked: the command then answers
`Refused: … is the last active operator. Make another account an operator first.`

```bash
docker compose exec web php artisan tesserarr:user:lock bob
docker compose exec web php artisan tesserarr:user:unlock bob
```

```text
Account Bob, bob (id 2) locked.
Account Bob, bob (id 2) unlocked.
```
