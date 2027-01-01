---
title: Roles and tokens
description: One catalogue of permissions for roles and API tokens, and the rules that protect it.
---

Roles and API tokens draw on **one** catalogue of permissions (decision records 0007 and 0016).

- **Roles.** *Operator* has every permission, *User* the ones a friend needs; your own roles sit in between. There can be
  several operators.
- **Guard rules.** The last operator cannot remove or demote themselves; nobody grants a permission they lack; every
  change of permissions is logged.
- **API tokens** carry the permissions picked for them, with presets for "arr connection" and "create invitations"
  (a satellite has its own token, made on the [Satellites](/tesserarr/install/satellite/) page, and it is not listed here). A token never does more than its owner can do *now*: a demoted owner
  takes their tokens down with them.
- Tokens are stored as hashes, show when they were last used, can expire and can be revoked at any time.

## The catalogue

| Permission | What it allows |
| --- | --- |
| `users.view` | See the user list |
| `users.manage` | Change the role of an account, lock and unlock accounts |
| `roles.manage` | Create own roles and change or delete them |
| `invitations.create`, `invitations.revoke` | Create and revoke invitations |
| `tokens.manage_own`, `tokens.manage_all` | Manage the own API tokens, or every account's |
| `login_methods.manage` | Configure the sign-in methods |
| `shares.manage`, `grants.manage` | Manage media shares, give grants |
| `catalog.browse`, `catalog.view_all` | Browse what is shared with you, see the whole catalogue |
| `connections.view`, `connections.manage` | See and manage the connections to the arr apps, Plex and Syncthing |
| `satellites.manage` | Register and revoke satellites |
| `status.view` | See the status page |
| `audit.view` | Read the audit log |
| `settings.manage` | Change the settings. Give it only to people you trust like yourself: they choose the mail server, which sees every invitation and recovery link sent by mail |
| `satellite.execute` | Run jobs; for satellite tokens only, never for accounts |

*Operator* holds every permission except `satellite.execute`; *User* holds `catalog.browse` and `tokens.manage_own`.
Neither built-in role can be changed or deleted, not even with `roles.manage`. Every permission except
`catalog.browse` and `tokens.manage_own` counts as administrative: an account with one of them sees the operator's
navigation.

Account ids are numbered in order. Without `users.view`, an account one may not act on therefore answers like one that
does not exist, so an answer does not say whether an id is taken. The exception are permissions whose pages list the
accounts themselves: `grants.manage` (the rules of a share) and `audit.view` (the filter of the audit log).

## Own roles

Under *Roles and permissions* you create a role, tick its permissions and save. You can tick only the permissions you
hold yourself, and you can change or delete a role only when you hold all of its permissions. Deleting a role gives its
accounts the role *User*. Each change is logged with the permissions added and removed. Changing a role, giving a role to
an account and making a role with administrative permissions ask for a fresh passkey or authenticator code. An open
invitation of an account whose role no longer allows it is revoked.

A new name may not look like the name of an existing role, so that nobody assigns the wrong one: not the same in
another writing (`FamiIy` next to `Family`), not with look-alike letters of another alphabet, and not the name a
built-in role is shown with in any language.

## How a permission is checked

One function decides every permission, in pages, the API and the command line (decision record 0016). It allows when
the account holds the permission **now** and is not locked, and, for a request with an API token, when the token carries
it as well. A demotion or a lock applies to the next request; nobody needs to sign in again.

The [API reference](/tesserarr/reference/api/) lists the permission each operation needs.

## API tokens

Under *API tokens* (`/tokens`) you create tokens for your own scripts and tools. Creating one asks for a fresh
passkey or authenticator code first. Give the token a name, choose a preset or tick the permissions yourself, and choose when it expires (30 days,
90 days, a year or never). You can tick only permissions you hold; the administrative ones are marked and are never
part of a preset. `satellite.execute` is never on the token of an account.

The token is shown **once**, right after you create it, with a copy button. Beside it are the three steps a script
needs: the base URL `https://<your installation>/api/v1/`, the header `Authorization: Bearer <token>` and a first call
to `GET /api/v1/me`. That call names the token's owner and what the token may do now. Afterwards Tesserarr keeps only its
SHA-256 hash: the token is not in the page, the session, the log or the audit log. Every token starts with `tsr_`, so
secret scanners recognise one that was pasted where it does not belong.

An account holds at most 100 tokens that still work; expired ones do not count. Revoke one to make room. The list is
shown 50 at a time, newest first.

The list shows each token's permissions, when it was last used and when it expires. Revoking one asks once more; the
token stops working with the next request. With `tokens.manage_all` the page lists the tokens of every account with
their owner, and you can revoke any of them; you still create tokens only for yourself.

Seeing and revoking your own tokens needs no permission: you can revoke them also after `tokens.manage_own` was taken
away. On the token path a token may make 300 requests a minute and a source address 600; beyond that the answer is
429.

A token stops working when it is revoked, when it expires and while its owner is locked. Issuing, refused issuing and
revoking are logged with the token's id, name and permissions, never the token. Revoking a token that made open
invitations offers to revoke those, too.

### From the command line

```bash
php artisan tesserarr:token:issue alice --name="Sonarr" --preset=arr --expires=90
php artisan tesserarr:token:issue alice --name="Script" --permission=catalog.browse --permission=status.view --expires=never
php artisan tesserarr:token:revoke 42
```

`tesserarr:token:issue` issues a token for the named account, capped at what that account holds, and prints it once on
a line of its own. `tesserarr:token:revoke` takes the token's id, the number before the bar. Both are logged with the
console as origin.

## Check it

```bash
docker compose exec web php artisan tesserarr:role:assign alice operator
```

```text
Role operator given to Alice, alice (id 1).
```
