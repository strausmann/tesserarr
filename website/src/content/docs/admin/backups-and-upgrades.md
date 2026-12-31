---
title: Backups and upgrades
description: Back up, upgrade, roll back and restore an installation, and what is lost without the keys.
---

The commands run in the folder with `compose.yaml` and `.env`, see [Getting started](/tesserarr/install/getting-started/).

## What to back up

| What | Holds |
| --- | --- |
| A database dump | accounts, shares, rules, connections, settings, the audit log |
| `.env` (and `tunnel.env` if you have one) | the keys that make parts of the dump readable |
| `compose.yaml` and `compose.override.yaml` | your changes to the stack |
| `./data/backups` | the dumps Tesserarr takes before migrations |

A file copy of `./data/postgresql` taken while PostgreSQL runs is not a backup. Tesserarr keeps no copy of your media.

## Make a backup

```bash
docker compose exec -T postgres pg_dump --format=custom -U tesserarr tesserarr > tesserarr.dump
docker compose exec -T postgres pg_restore --list < tesserarr.dump
```

The second command reads the file back. Its output starts like this:

```text
;
; Archive created at 2026-12-29 22:16:10 UTC
;     dbname: tesserarr
```

A dump holds the whole database. Keep it as safe as the server and away from the server.

Tesserarr takes a dump only before a migration, so schedule your own. This line for `crontab -e` writes one every night
(replace both folders; `%` has to be written `\%` in a crontab):

```text
30 3 * * * cd /opt/tesserarr && docker compose exec -T postgres pg_dump --format=custom -U tesserarr tesserarr > /srv/backups/tesserarr-$(date +\%F).dump
```

The next morning `ls -l /srv/backups` shows the file of that day with a size above zero.

## Upgrade

An upgrade is a new image tag. PostgreSQL is pinned in `compose.yaml`: when a release changes the file, take the new one too. Set `TESSERARR_IMAGE_TAG` in `.env`, then:

```bash
docker compose up -d --wait
docker compose logs migrate
```

With pending migrations the log says:

```text
Backup written: pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.82.dump (102786 bytes)
...
  2026_12_23_100000_allow_audit_retention_prune .................. 8.60ms DONE
```

With nothing pending it says `Nothing to migrate; no backup written.`

The one-off `migrate` container runs `artisan tesserarr:migrate` before the others start:

1. When migrations are pending, it writes a `pg_dump` backup to `./data/backups` first and keeps the newest number set
   under [general settings](/tesserarr/admin/settings/) (five by default; `TESSERARR_BACKUP_KEEP` overrides it).
2. When the backup fails or is empty, it stops without migrating. An empty database, on the first start, needs none.
3. Only then it migrates.

Before all of this it waits for the database server, up to 60 seconds each time, because a restart of all containers at
once (a stack manager, a reboot of the host) does not keep their order. When the connection is lost before the first
migration has begun, it starts over, three attempts in all. A backup counts only when the lock was held until the dump
had ended; else it is discarded. An attempt that starts over dumps again and replaces the backup this run wrote before,
so older backups stay; it keeps that one too when other migrations have run in between. Once a migration has begun, it
tries nothing again.

The states a starting server is in are recognised by the SQLSTATE or by the English messages of PostgreSQL, libpq and
PgBouncer. With translated server messages, or behind a pooler that answers in its own words, the run may stop at once
instead of waiting; `migrate` expects a direct connection to PostgreSQL.

The version in the file name is the version that was about to migrate, so the dump holds the state **before** it.

## When a migration fails

`docker compose up` stops with an error for `migrate`, and the other containers are not started on the new version.
`docker compose logs migrate` ends like this:

```text
Migration failed (Illuminate\Database\QueryException); the backup pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.83.dump is kept.
Backups, complete ones first:
  pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.83.dump  taken 2026-12-29 22:15:07 UTC  complete
To go back: tesserarr:restore <name>. Everything entered after the time that backup was taken is missing then.
```

Do not try `up` again and again: the database may be half migrated. You can

- [roll back](#roll-back) to a complete backup and the previous version, or
- wait for a fixed release and upgrade to it.

When the list holds no complete backup, the last line says `There is no complete backup` instead: restoring one of those
brings the half finished upgrade back. Upgrade to a fixed release, or go back with a [dump of your own](#make-a-backup)
from before the upgrade.

**Complete or half finished.** At the end of every run with nothing left to migrate, `migrate` records in the database
which migrations have run. A backup is *complete* when the database matches that record. After an upgrade that stopped
half-way it does not: later backups end in `-mid-upgrade.dump`, and only the newest of these is kept. It never replaces
a complete one. A run that leaves nothing to migrate records the state anew, also a run of the previous version on a
half migrated database: from then on that state is complete again.

A database without such a record, one from an earlier preview, is taken as complete, and the log says so.

## Roll back

Migrations only go forward. To go back after an upgrade that migrated, restore a backup from before the migration and
start the **previous** image. Everything entered after the backup was taken is lost. What was taken away since is not
simply given back, see [what a restore ends and takes over](#what-a-restore-ends-and-takes-over).

Stop the application and list the backups while `TESSERARR_IMAGE_TAG` still names the new version:

```bash
docker compose stop web worker scheduler reverb
docker compose run --rm --no-deps migrate artisan tesserarr:restore
```

```text
+---------------------------------------------------------------+-------------------------+----------+
| Backup                                                        | Taken                   | State    |
+---------------------------------------------------------------+-------------------------+----------+
| pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.82.dump | 2026-12-29 22:15:07 UTC | complete |
+---------------------------------------------------------------+-------------------------+----------+
```

The complete ones are listed first, newest first. Take the newest one from before the upgrade you want to undo:

```bash
docker compose run --rm --no-deps migrate artisan tesserarr:restore pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.82.dump
```

```text
Restoring pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.82.dump into a new database …
Restored pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.82.dump. The database as it was is kept as tesserarr_before_20261230120000.
Once everything is fine you can remove it: docker compose exec postgres dropdb -U tesserarr tesserarr_before_20261230120000
Ended in the restored database: 3 session(s), 1 open invitation(s), 0 confirmation link(s), 0 pending request(s), 0 waiting mail(s).
Everybody has to sign in again.
Taken over from the current database:
  API token revoked again: #12 "old laptop" (account #3)
  Satellite revoked again: #2 "cellar"
```

The command reads the file first and writes into a new database. Only when that worked it renames the database in use
and puts the new one in its place, both in one step. From the start to the end the database accepts no connection, and
neither `migrate` nor a second restore can run. A wrong name, a damaged file or a failed restore leaves the database in
use unchanged. When `pg_restore` fails, the command shows its last error lines, with the values they quote left out, and
says what to do next.

Then set `TESSERARR_IMAGE_TAG` back to the previous tag. If you replaced `compose.yaml` with the upgrade, put the
previous file back as well: an older image may not start with a newer one. The `reverb` service of an image from before
the current file, for example, needs the application key, which the current file no longer gives it. Then:

```bash
docker compose up -d --wait
docker compose logs migrate
```

The log says `Nothing to migrate; no backup written.` When the upgrade ran no migration, setting the previous tag, with its
`compose.yaml`, and `docker compose up -d --wait` is all.

Once everything is fine, remove the kept database with the name from the output:

```bash
docker compose exec postgres dropdb -U tesserarr tesserarr_before_20261230120000
```

If you rename the kept database back by hand instead of restoring a backup with the command, old sign-ins, links,
tokens and locks come back as they were then, and nothing reconciles them. Before you start the application, run
`docker compose run --rm --no-deps migrate artisan tesserarr:restore --after-manual-restore` to end sessions and open
links, then revoke and lock again by hand what you had revoked or locked since. The PGP keys are those of the backup
then: check them by hand too.

### What a restore ends and takes over

A backup holds the state of one moment. Without more, restoring it would bring back every token revoked since and every
account locked since. So the command reconciles the new database before it puts it in use.

It always ends, in the restored database:

- every session and every "remember me", wherever sessions are kept: everybody signs in again,
- open invitations, recovery links and setup links,
- links to confirm an address, the address changes waiting for them, requests to link an identity, and mails that
  still wait to be sent.

It then compares with the database that was in use, which it only reads and reads in full before the backup is loaded,
and takes over:

- API tokens and satellites revoked since the backup,
- accounts locked since the backup,
- accounts removed since the backup: they come back, locked,
- sign-in methods and sign-in providers switched off or removed since the backup, and providers whose issuer was
  changed since: they are switched off.

The comparison errs on the side of less access: a token, satellite or account that the backup holds and the current
database does not is treated as revoked or removed, even when that is because you restored an older backup before.
It never leaves the instance without an operator. When every active operator would be locked, exactly one stays open
and the command names it: check its password, second factors and identities at once. It takes one who can sign in with
what is switched on today; only when there is none, one for whom a way has to stay on. Both are judged after the ways a
recovery switched off are off again, so a way that no longer signs anybody in does not count. Among those it prefers an account
that still exists, then the one seen last.

A method or provider stays on, with a warning, only when it is the last way an operator has to sign in. When no operator
can sign in after the restore, the command says so and names the way back:

```bash
docker compose run --rm --no-deps migrate artisan tesserarr:invite:recovery --id=3
```

Add `--enable-password` or `--enable-passkey` when the command suggests it: a recovery link sets a password or a
passkey, so one of the two has to be switched on, and an account with a second factor needs passkeys (see below). The
sign-in method is switched on only when the link is issued.

**PGP keys.** The key of the backup stays only when the account holds the same one today. Where it holds another one today,
that one is taken over and checked again. Where today's key cannot be taken over (unreadable, expired, revoked), the
restored account has no key and **nothing is mailed to it until it stores one**, whatever the setting for accounts
without a key says. The account's Account page says so. There its owner stores a key; where mail without a key is sent,
they can also go on without one after a fresh confirmation. Where it is not sent, only a key helps. The page of the
account under Users shows the hold too. A key its owner removed since the backup stays removed. The key of an account
removed since does not come back either, and mail to it is held back the same way. The command names each such account.
When mail without a key is withheld
today, it stays withheld, whatever the backup says.

**Account addresses.** The confirmed address of the backup stays only when the account has the same one today. Where it
has another one today, that one is taken over. Where it has none today (removed, released, or the account removed since),
the restored account has none either. An address that cannot be compared is not confirmed any more. So a recovery link or
an automatic assignment never goes by a former address. The command names each such account, never an address; such a
person confirms an address again on the Account page.

**Sign-ins switched off after a recovery.** What a recovery link switched off is never switched on again: off is what is
off today or in the backup, also where the person has allowed it again since (the command names these accounts). Where
ways were switched off after the backup was taken, a password, passkey or linked sign-in of the backup that the account
no longer has today is switched off too. A way still waiting for the second factor
keeps waiting where the backup holds it. Where an account is left without a way, the command says so and names the
command for a recovery link; it switches nothing on.

**An operator who lost their second factor.** When the passkey or authenticator app of an operator changed since the
backup, or nobody can sign in, redeem a recovery link with a **new passkey, not with a password**: a password does not
stand in for a second factor. When passkey sign-in is off, the command names `--enable-passkey`, which switches it on
with the link. Afterwards remove the old factor and set up a new one on the Account page.

Some things come back and are **not** changed, because you may be restoring to undo exactly that. The command lists
them per account, with the command or page to take them away:

- passkeys, authenticator apps and sign-in identities removed or replaced since the backup,
- passwords changed and recovery codes used since the backup,
- a second factor set up since the backup, which is gone: the account signs in without one again,
- access rules removed since the backup, or switched off since because their folder was gone,
- roles and rights taken since the backup,
- second factor rules that were stricter: the second factor for everybody, how far a sign-in method or provider is
  trusted, linking accounts by e-mail address.

Suggested commands name accounts and rules by their number only, so that they can be copied as they are:

```bash
docker compose run --rm --no-deps migrate artisan tesserarr:user:lock --id=3
docker compose run --rm --no-deps migrate artisan tesserarr:grant:set --rule=7 --remove
```

To see the same list beforehand, without changing anything and while the application runs:

```bash
docker compose run --rm --no-deps migrate artisan tesserarr:restore <file> --dry-run
```

The result is also an entry in the [audit log](/tesserarr/admin/audit-log/) of the restored database.

**Check by hand afterwards.** Share settings, connections and their keys, mail settings and general settings are not
compared (except for the setting on mail without a key, below): what you changed since the backup is back as it was. What was created after the backup, such as accounts,
tokens or satellites, is gone and has to be created again.

### When the current database cannot be compared

The command refuses and changes nothing when the database in use holds no accounts, cannot be read, or belongs to
another installation (every installation has its own number, which travels with its backups). It also stops when the
connection is lost while the database is being read; run it again then. A backup made before installations had a number
is refused too when it shares no account, token or satellite with the database in use, as after a move.

When that is expected, for example because the database is damaged or you move a backup to an installation that was set
up anew, say so:

```bash
docker compose run --rm --no-deps migrate artisan tesserarr:restore <file> --without-comparison
```

Nothing is taken over then: tokens, satellites and accounts revoked, locked or removed since the backup are back, and
the PGP keys of the backup apply, also one its owner replaced or removed since. The command marks each key as not checked
and names how many accounts have one and what `mail.without_key` says. Go
through them by hand. No account address stays confirmed, because none can be compared: everybody confirms theirs again.
The same holds after `--after-manual-restore`.

### When the connection to the database server is lost

When the server restarts or ends the session during a restore, the command connects again (for up to half a minute),
opens the database and says where things stand:

```text
Restore failed: pg_restore exited with code 1.
The database in use is unchanged and open.
```

It says `The databases were swapped all the same` when the connection broke after the swap. When another restore or
`migrate` has started in the meantime, it says so and leaves the database to that run. When the server does not
come back, it names the closed database and the command that opens it:

```text
The database server does not answer. The database tesserarr may be closed for new connections, and the half loaded copy tesserarr_restore_20261230120000 may be left.
```

```bash
docker compose exec postgres psql -U tesserarr -d postgres -c 'alter database "tesserarr" allow_connections true'
```

### When a restore was interrupted

A restore that was stopped in the middle (Ctrl+C, a restart of the host) has swapped both databases or none. It can
leave the database closed for connections and a half loaded copy `tesserarr_restore_<time>` behind. The next
`docker compose up -d --wait`, restore or list of backups opens the database again and names the copy:

```text
An interrupted restore left the database closed for connections; it is open again, with the data from before that restore.
Left over from an interrupted restore: tesserarr_restore_20261230120000. Remove with: artisan tesserarr:restore --remove-leftovers
```

The copy takes as much disk space as it had loaded. Remove it with:

```bash
docker compose run --rm --no-deps migrate artisan tesserarr:restore --remove-leftovers
```

```text
Removed tesserarr_restore_20261230120000.
```

The command removes only such copies of this database, never a `_before_` database.

## Restore on an empty system

You need `compose.yaml`, your saved `.env` and a dump. Put them into a new folder, set `TESSERARR_IMAGE_TAG` to the
version that last ran (or a newer one), then:

```bash
docker compose up -d --wait postgres
docker compose exec -T postgres pg_restore --exit-on-error --no-owner -U tesserarr -d tesserarr < tesserarr.dump
docker compose run --rm --no-deps migrate artisan tesserarr:restore --after-manual-restore
docker compose up -d --wait
```

`pg_restore` puts everything back as it was, sessions and open links included. The third command ends those, before the
application starts. It has nothing to compare with: revoke by hand what you had revoked, locked or removed after the dump
was taken, see the list [above](#what-a-restore-ends-and-takes-over).

Then [check that the keys fit the data](#check-the-keys).

Satellites and API tokens that existed when the dump was taken work again, also ones revoked later: the database holds
their hashes. Passkeys work as long as `APP_URL` has the same host name.

## Check the keys

The self-test decrypts stored values, so a key that does not belong to the data shows up:

```bash
docker compose exec web php artisan tesserarr:selftest
```

```text
OK    stored_secrets APP_KEY opens every stored secret (2).
OK    personal_data  The keys for personal data open every stored value (1).
```

A line with `FAIL` names the variable to put back. On an instance that holds nothing encrypted yet the two lines say that
there is nothing to check. Then try the connections:

```bash
docker compose exec web php artisan tesserarr:connection:test --all
```

```text
Sonarr [sonarr] sonarr: ok, version 4.0.15, 6 ms
```

## Upgrade PostgreSQL to a new major version

A new major version of PostgreSQL cannot read the data folder of the old one. Move the data with a dump, and keep the
old folder until the new one works. Do this only when the `compose.yaml` of a release names the new PostgreSQL image:
the backups before a migration are made with the `pg_dump` in the Tesserarr image, which cannot read a server newer
than itself.

1. Stop the application, so that nothing is written after the dump: `docker compose stop web worker scheduler reverb`.
   Then make a [backup](#make-a-backup) and keep `compose.yaml` as `compose.yaml.old`.
2. Stop everything: `docker compose down`.
3. Take the new `compose.yaml`. In the `postgres` service, point the volume at a new folder, for example
   `./data/postgresql-new:/var/lib/postgresql`.
4. Start only the database and restore into it, then start the rest:

```bash
docker compose up -d --wait postgres
docker compose exec -T postgres pg_restore --exit-on-error --no-owner -U tesserarr -d tesserarr < tesserarr.dump
docker compose up -d --wait
docker compose exec postgres psql -U tesserarr -tAc "show server_version"
docker compose exec web php artisan tesserarr:selftest
```

The `psql` line prints the new version, and the self-test reports no failure.

**Way back:** `docker compose down`, put `compose.yaml.old` back and `docker compose up -d --wait`. The old folder was not
touched; what was written after the switch is lost. Once you are sure, remove the old folder.

## Without the keys

| Lost | Gone | Kept, or how to get it back |
| --- | --- | --- |
| `APP_KEY` | API keys of the connections, client secrets of OIDC providers, authenticator app secrets, recovery codes, sessions, mails still queued | Accounts, passwords, passkeys, shares, rules, the log. Enter the keys and secrets again; [reset the factor](/tesserarr/admin/mfa-and-recovery/#when-someone-lost-their-device) of those who used an authenticator app. |
| `TESSERARR_PII_KEY` | E-mail addresses, PGP keys, invitation notes, the mail account | Accounts and everything else. |
| `TESSERARR_BLIND_INDEX_KEY` | nothing for good: addresses are not found until the index is computed again | See below. |

To replace a lost `TESSERARR_BLIND_INDEX_KEY`, make two new random values (`echo "base64:$(openssl rand -base64 32)"`),
put one into `TESSERARR_BLIND_INDEX_KEY` and the other into a new line `TESSERARR_BLIND_INDEX_PREVIOUS_KEY` of `.env`,
then:

```bash
docker compose up -d --wait
docker compose exec web php artisan tesserarr:pii:rotate
```

Remove the `TESSERARR_BLIND_INDEX_PREVIOUS_KEY` line and run `docker compose up -d --wait` again. A change to `.env` only
reaches the containers through `up -d`. The self-test now reports no failure for `personal_data`.

## Backups on the status page

The **Status** page lists the backups taken before migrations: date, app version and size, the total, how many are kept and
how much room is left in the folder. A version that ends in `-mid-upgrade` marks a backup of a half migrated state. The
page warns when the folder cannot be written (the next migration would not run) or when less than twice the size of the
newest backup is free. The files are listed, never offered for download: a dump holds every table.

## Open tabs

A tab that is open during an upgrade keeps the interface of the old version. It notices the new version from the next
answer of the server and shows **New version available**, without reloading by itself, so nothing that is being typed is
lost. The next page a user opens loads the new version anyway. See [version and updates](/tesserarr/using/updates/).
