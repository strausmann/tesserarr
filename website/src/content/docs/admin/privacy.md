---
title: Personal data
description: What Tesserarr encrypts, how addresses are found and confirmed, changing the keys, and where the protection ends.
---

Tesserarr keeps as little personal data as it can, and what it keeps is encrypted at rest.

## What is encrypted

| Data | Where | How |
| --- | --- | --- |
| Account address (confirmed, and the one waiting for its link) | `users.email`, `users.pending_email` | encrypted with `TESSERARR_PII_KEY` (AES-256-GCM) |
| Address a sign-in provider reported | `identities.email` | encrypted the same way |
| PGP key for encrypted mail | `users.pgp_public_key` | encrypted the same way |
| Mail on the queue (the confirmation link, later invitations) | `jobs`, `failed_jobs` | the queued job is encrypted with `APP_KEY`; jobs are short-lived |
| Sessions (a form that failed its validation keeps its input there) | `sessions` | encrypted with `APP_KEY` (`SESSION_ENCRYPT`, on by default) |

The fingerprint of a PGP key is not stored in the clear: it leads to the key on a key server and there to a name and
an address. What *My account* shows of a key (fingerprint, expiry) is noted when the key is stored (for keys stored
earlier: by the scheduler afterwards), encrypted like the key (`users.pgp_key_facts`).

An address is found through a blind index: an HMAC-SHA256 of the address with a key of its own,
`TESSERARR_BLIND_INDEX_KEY`. The address is normalised first (spaces around it removed, Unicode NFC, lower case, the
domain in its ASCII form), so `Alice@Example.org` and `alice@example.org` are one address. The index reveals nothing
without the key.

Both keys come from the environment only (see [Configuration](/tesserarr/install/configuration/)). They are never
stored in the database, written to a log or sent to the browser. The central instance does not start without them,
and refuses a `TESSERARR_PII_KEY`, or a previous key, that equals `APP_KEY`.

## Addresses: optional, unique, confirmed

- An account needs no address; it signs in with its username.
- An address counts only after its owner opened the link sent to it. The link works once and for 60 minutes. Until
  then the address is reserved for 24 hours; after that another account may claim it, and the account that held it waits
  another 24 hours for it. The table `email_reservation_history` remembers this with the blind index of the address, not
  the address itself.
- One address belongs to one account. Entering an address that another account holds or reserves is refused with
  "This address is already the address of another account", without naming that account. A user can check ten
  addresses an hour; each refusal is in the audit log.
- The token of the link is in its fragment (`/email/confirm#…`), which the browser never sends: it appears in no
  access log, referer or session. The link is built from `APP_URL`, never from the address a request came in on, and the instance answers
  only to the host of `APP_URL` (and `TESSERARR_TRUSTED_HOSTS`).
- Changing a confirmed address keeps the old one valid until the new one is confirmed, and the old address is told
  about the change.
- Addresses can be entered only while the operator allows them (setting `email.allowed`) and mail can be sent. With a
  mailer that only writes to the log, nothing can be confirmed.
- The address a provider reports stays with that sign-in method. It is not unique, and no sign-in ever changes the
  account address. When an account has no address, *My account* offers the provider's address to take over.
- Changing your own confirmed address needs a confirmation with your second factor, on every path (also an operator
  on their own user page).
- An operator enters an address for somebody on the user's page; it counts once its owner confirms it. A reservation
  can be released there at once.

## Who sees an address

- Everyone sees their own addresses and their own activity under *My account*.
- The account addresses of others are shown only to holders of `users.view`.
- The audit log stores ids, never addresses; names are looked up when the log is shown. One exception: the entry for
  removing an account keeps its username, so that the log can still name it. Entries that a preview version wrote for
  rules on shares and for renames hold usernames too: the log is never rewritten, they leave with the
  [retention](/tesserarr/admin/audit-log/#retention).
- Every log channel replaces addresses with `[email]`, also in the messages and traces of errors. The access log
  writes the token of a confirmation link as `[redacted]`.

## Changing the keys

1. Put the old key into `TESSERARR_PII_PREVIOUS_KEYS` (comma-separated, several are possible) and the new one into
   `TESSERARR_PII_KEY`. For the blind index, put the old key into `TESSERARR_BLIND_INDEX_PREVIOUS_KEY` and the new one
   into `TESSERARR_BLIND_INDEX_KEY`.
2. Restart. Everything stays readable: values written with a previous key are still decrypted, and an address is still
   found and stays unique under the previous blind index key until the rotation is done.
3. Count first, then rewrite:

   ```bash
   php artisan tesserarr:pii:rotate --dry-run
   php artisan tesserarr:pii:rotate
   ```

   The command rewrites every value with the current key and computes the blind index again when a previous blind
   index key is set. It works in batches and can be run again. It prints counts only.
4. Remove the previous keys and restart.

## How we check this

A test runs in CI on every pull request: `tests/Privacy/PlaintextSweepTest.php`, the job "PHP — plain-text sweep for
personal data". It looks for the plain text of an address everywhere the application could have left it.

It runs ten flows through the application, each with an address made up for it:

1. inviting a new person by mail,
2. redeeming the invitation with a password,
3. requesting and confirming an account address,
4. signing in by address,
5. a failed sign-in by address,
6. a first sign-in through an OIDC provider that reports an address,
7. a first sign-in through the header, which reports an address too,
8. a mail that cannot be delivered: once to a port nobody listens on, and twice to a server that names the recipient in
   its refusal,
9. a form that fails its validation,
10. removing an account while a mail for it waits.

A real queue worker delivers the mail. After every step the test searches:

- **Every text column of every table.** The columns come from the database itself, so a table added later is searched
  without anybody adding it to a list. That includes the queue (`jobs`, `failed_jobs`), the sessions and the cache.
- **The address in three more shapes**: URL-encoded, and as Base64 in each of the three places it can start inside a
  group of three bytes. The sessions table stores its payload as Base64.
- **Every stored session, decoded**, the way the application reads it with its key. A failed form puts its input into
  the session, so the question is what a session says once it is opened.
- **Every log**: the log files, the channels a container shows, and what the queue worker printed.

A hit anywhere fails the test. It names the step, the table and column (or the log), and the shape.

A display name is searched in the sessions, the queue and the cache only, and only as stored text. The user list keeps
it in plain text on purpose, and a form shows it again after an error, so a decoded session may hold it. A stored
session must not.

The run uses the settings of production: the database as queue, session store and cache, encrypted sessions and log
level `debug`. The defaults of the test kit would leave those tables empty, and a search over empty tables proves
nothing.

Each protection was also taken away once, to see the test turn red for the right reason. These were the encryption of
the provider address, the encrypted queue job, the translation of a delivery failure and the redaction of one log
channel. For the sessions, they were the filter that keeps an address out of the flashed input and the encryption of
the session itself.

What the test cannot see: a value an attacker finds in the memory of the running application, and a secret in a place
the test does not run through. A new flow that handles an address belongs in this test.

## Where the protection ends

Encryption protects against a stolen database dump, a backup and a shared log. It does not protect against somebody
who has taken over the running application: it holds the keys while it runs.

## Check it

Counts only, changes nothing. It fails with `Could not decrypt the data.` when `TESSERARR_PII_KEY` does not fit the
database:

```bash
docker compose exec web php artisan tesserarr:pii:rotate --dry-run
```

```text
users.email: 0 of 1 would be re-encrypted
users.pending_email: 0 of 0 would be re-encrypted
...
```
