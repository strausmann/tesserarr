---
title: Backups and upgrades
description: Back up, upgrade, roll back and restore an installation, and what is lost without the keys.
---

The commands run in the folder with `compose.yaml` and `.env`, see [Getting started](/tesserarr/install/getting-started/).

## What to back up

| What | Holds |
| --- | --- |
| A database dump | accounts, shares, rules, connections, settings, the audit log |
| `.env` | the keys that make parts of the dump readable |
| `compose.yaml` | your changes to the stack |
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

A dump holds the whole database. Keep it as safe as the server, away from the server, and take one regularly, for
example with cron.

## Upgrade

An upgrade is a new image tag. Set `TESSERARR_IMAGE_TAG` in `.env`, then:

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
2. When the backup fails or is empty, it stops without migrating.
3. Only then it migrates.

The version in the file name is the version that was about to migrate, so the dump holds the state **before** it.

## Roll back

Migrations only go forward. To go back after an upgrade that migrated, restore the dump from before the migration and
start the **previous** image. Everything written since the upgrade is lost.

```bash
docker compose stop web worker scheduler reverb
docker compose run --rm -T --no-deps --entrypoint ls migrate -1 /var/lib/tesserarr/backups
docker compose run --rm -T --no-deps --entrypoint cat migrate /var/lib/tesserarr/backups/<file> > restore.dump
docker compose exec -T postgres dropdb --force -U tesserarr tesserarr
docker compose exec -T postgres createdb -U tesserarr tesserarr
docker compose exec -T postgres pg_restore --exit-on-error --no-owner -U tesserarr -d tesserarr < restore.dump
```

`<file>` is the newest `pre-migrate-…dump` of the list. Then set `TESSERARR_IMAGE_TAG` back to the previous tag and:

```bash
docker compose up -d --wait
docker compose logs migrate
```

The log says `Nothing to migrate; no backup written.` When the upgrade ran no migration, setting the previous tag and
`docker compose up -d --wait` is all.

## Restore on an empty system

You need `compose.yaml`, your saved `.env` and a dump. Put them into a new folder, set `TESSERARR_IMAGE_TAG` to the
version that last ran (or a newer one), then:

```bash
docker compose up -d --wait postgres
docker compose exec -T postgres pg_restore --exit-on-error --no-owner -U tesserarr -d tesserarr < tesserarr.dump
docker compose up -d --wait
```

Then check that the keys fit the data. The self-test does **not** find a wrong key:

```bash
docker compose exec web php artisan tesserarr:pii:rotate --dry-run
docker compose exec web php artisan tesserarr:connection:test --all
```

```text
users.email: 0 of 1 would be re-encrypted
...
Sonarr [sonarr] sonarr: ok, version 4.0.15, 6 ms
```

`Could not decrypt the data.` from the first command means `TESSERARR_PII_KEY` is not the one of the dump.
`unauthorized (no_key)` from the second means `APP_KEY` is not.

Satellites and API tokens keep working: the database holds their hashes. Passkeys work as long as `APP_URL` has the same
host name.

## Without the keys

| Lost | Gone | Kept, or how to get it back |
| --- | --- | --- |
| `APP_KEY` | API keys of the connections, client secrets of OIDC providers, authenticator app secrets, recovery codes, sessions, mails still queued | Accounts, passwords, passkeys, shares, rules, the log. Enter the keys and secrets again; [reset the factor](/tesserarr/admin/mfa-and-recovery/#when-someone-lost-their-device) of those who used an authenticator app. |
| `TESSERARR_PII_KEY` | E-mail addresses, PGP keys, invitation notes, the mail account | Accounts and everything else. |
| `TESSERARR_BLIND_INDEX_KEY` | nothing for good: addresses are not found until the index is computed again | Set a new `TESSERARR_BLIND_INDEX_KEY`, set `TESSERARR_BLIND_INDEX_PREVIOUS_KEY` to another random key, run `tesserarr:pii:rotate`, remove the previous one. |

## Backups on the status page

The **Status** page lists the backups taken before migrations: date, app version and size, the total, how many are kept and
how much room is left in the folder. It warns when the folder cannot be written (the next migration would not run) or when
less than twice the size of the newest backup is free. The files are listed, never offered for download: a dump holds every
table.

## Open tabs

A tab that is open during an upgrade keeps the interface of the old version. It notices the new version from the next
answer of the server and shows **New version available**, without reloading by itself, so nothing that is being typed is
lost. The next page a user opens loads the new version anyway. See [version and updates](/tesserarr/using/updates/).
